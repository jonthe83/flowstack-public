<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('webhook');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
$GLOBALS['_FLOW_WEBHOOK_TENANT'] = true; // tenant från värdnamnet eller kundens token (src/tenant.php), aldrig från ett fält i anropet
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET' && (string) ($_GET['action'] ?? '') === 'warm') {
    $GLOBALS['_FLOW_WARM'] = true;
    $GLOBALS['_FLOW_BOOT_LAZY'] = true;
}
require __DIR__ . '/src/bootstrap.php';
flow_background_reject_cron();

header('Content-Type: application/json; charset=utf-8');

if (!empty($GLOBALS['_FLOW_WARM']) && function_exists('flow_warm_respond')) {
    flow_warm_respond();
}

$flowHookGetAction = '';
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET') {
    $flowHookGetAction = (string) ($_GET['action'] ?? '');
    // Skrivande data.*-åtgärder: bara POST med token i header. Stängs före token fångas.
    if (in_array($flowHookGetAction, ['data.cutover_all', 'data.rollback_type', 'data.restore_doc', 'data.set_storage'], true)) {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Använd POST.']);
        exit;
    }
    if (in_array($flowHookGetAction, ['data.inkorg_counts', 'data.inkorg_page_compare', 'data.inkorg_probe', 'diag.mina', 'diag.opcache', 'data.inkorg_trace'], true) && function_exists('flow_cron_capture_query_token')) {
        flow_cron_capture_query_token();
    }
}
flow_reject_get_webhook_token();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $flowHookGetAction === 'data.inkorg_trace') {
    // Läser Inkorgs diagnostikring (data/.private/inkorg-trace.json). Ingen databas. &clear=1 tömmer.
    require_once __DIR__ . '/src/data_cutover_all.php';
    require_once __DIR__ . '/src/inkorg_trace.php';
    $flowTraceInput = $_GET;
    unset($flowTraceInput['token']);
    $result = flow_inkorg_trace_dispatch($flowTraceInput);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $flowHookGetAction === 'diag.opcache') {
    require_once __DIR__ . '/src/data_cutover_all.php';
    $result = flow_diag_opcache_dispatch();
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !in_array($flowHookGetAction, ['data.inkorg_counts', 'data.inkorg_page_compare', 'data.inkorg_probe', 'diag.mina', 'diag.opcache', 'data.inkorg_trace'], true)) {
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' && !in_array($flowHookGetAction, ['data.inkorg_counts', 'data.inkorg_page_compare', 'data.inkorg_probe', 'diag.mina'], true)) {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Använd POST.']);
    exit;
}

try {
    $store = flow_boot();
} catch (Throwable $e) {
    $busy = $e instanceof FlowDbBusyException;
    http_response_code($busy ? 503 : 500);
    if ($busy && function_exists('flow_pdo_is_background') && flow_pdo_is_background() && !headers_sent()) {
        header('Retry-After: 3');
    }
    echo json_encode([
        'ok' => false,
        'error' => $busy ? 'Databasen är upptagen. Försök igen om en stund.' : 'Något gick fel.',
        'busy' => $busy ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = isset($GLOBALS['_FLOW_RAW_BODY']) && is_string($GLOBALS['_FLOW_RAW_BODY'])
    ? $GLOBALS['_FLOW_RAW_BODY']
    : (file_get_contents('php://input') ?: '');
$input = [];
if ($raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}
if (!$input) {
    $input = $_POST;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $input = $_GET;
    unset($input['token']);
}

$flowHookAction = trim((string) ($input['action'] ?? ''));
// Action får komma i query på POST (hook.php?action=...). Token får aldrig det: den läses bara ur header eller kropp.
if ($flowHookAction === '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $flowHookAction = trim((string) ($_GET['action'] ?? ''));
    if ($flowHookAction !== '') {
        $input['action'] = $flowHookAction;
    }
}
// AgentApi skickar ofta type, eller bara orders_read. Utan fortnox.-prefixet
// träffar anropet order-callbacken och svarar 404 not_found.
$flowOrdersReadName = static function (mixed $name): string {
    if (!is_string($name)) {
        return '';
    }
    $name = strtolower(trim($name));
    if ($name === 'fortnox.orders_read' || $name === 'orders_read') {
        return 'fortnox.orders_read';
    }

    return '';
};
$flowOrdersRead = $flowOrdersReadName($flowHookAction);
if ($flowOrdersRead === '' && $flowHookAction === '') {
    foreach ([$input['type'] ?? null, $input['event'] ?? null, $_GET['action'] ?? null] as $flowOrdersReadCandidate) {
        $flowOrdersRead = $flowOrdersReadName($flowOrdersReadCandidate);
        if ($flowOrdersRead !== '') {
            break;
        }
    }
}
if ($flowOrdersRead !== '') {
    $flowHookAction = $flowOrdersRead;
    $input['action'] = $flowOrdersRead;
}
// Kundunika actions (omtago., wix., solkampanj., webshop.) finns bara för kunder som registrerat dem (kunder/<mapp>/hooks.php, krok webhooks).
if (!flow_ext_webhook_allowed($flowHookAction) || !flow_ext_webhook_allowed((string) ($input['action'] ?? ''))) {
    flow_ext_not_found();
}
flow_ext_flush_modules(); // kundens kodfiler (kroken modules), nu när tenant är vald
if (str_starts_with($flowHookAction, 'ordrar.') && !flow_ext_module_active('purchase.php')) { // Ordrar kräver Inköpsmodulen (etapp 11f)
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Okänd åtgärd.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$flowForanmalanAction = $flowHookAction !== '' ? $flowHookAction : trim((string) ($input['type'] ?? ''));
if (in_array($flowForanmalanAction, ['foranmalan_pdf.start', 'foranmalan_pdf.status', 'foranmalan_pdf.get', 'foranmalan_pdf.set_installer_signature', 'foranmalan_pdf.selfcheck'], true)) {
    require_once __DIR__ . '/src/foranmalan_pdf.php';
    $input['action'] = $flowForanmalanAction;
    $result = function_exists('flow_foranmalan_pdf_dispatch')
        ? flow_foranmalan_pdf_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'seom.fullmakt_status' || $flowHookAction === 'seom.customer_signed') {
    $result = $flowHookAction === 'seom.customer_signed'
        ? (function_exists('flow_seom_customer_signed_dispatch')
            ? flow_seom_customer_signed_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400])
        : (function_exists('flow_seom_fullmakt_status_dispatch')
            ? flow_seom_fullmakt_status_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400]);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'test_lead.audit') {
    $result = function_exists('flow_test_lead_audit_dispatch')
        ? flow_test_lead_audit_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'omtago.lead_status' || $flowHookAction === 'omtago.reopen_test' || $flowHookAction === 'omtago.key_status') {
    if ($flowHookAction === 'omtago.reopen_test') {
        $result = function_exists('flow_omtago_reopen_test_dispatch')
            ? flow_omtago_reopen_test_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'http_status' => 400];
    } elseif ($flowHookAction === 'omtago.key_status') {
        $result = function_exists('flow_omtago_key_status_dispatch')
            ? flow_omtago_key_status_dispatch()
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'http_status' => 400];
    } else {
        $result = function_exists('flow_omtago_lead_status_dispatch')
            ? flow_omtago_lead_status_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'http_status' => 400];
    }
    $status = (int) ($result['http_status'] ?? 200);
    unset($result['http_status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'wix.spam_check') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Fel token.\n";
        exit;
    }
    $result = function_exists('flow_wix_spam_dispatch')
        ? flow_wix_spam_dispatch(is_array($input) ? $input : [])
        : ['status' => 400, 'text' => "Okänd åtgärd.\n"];
    http_response_code((int) ($result['status'] ?? 200));
    header('Content-Type: text/plain; charset=utf-8');
    echo (string) ($result['text'] ?? '');
    exit;
}
if ($flowHookAction === 'inkorg.list_rebuild') {
    if (!function_exists('flow_inkorg_list_rebuild_authorized') || !flow_inkorg_list_rebuild_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_inkorg_list_rebuild_hook')
        ? flow_inkorg_list_rebuild_hook()
        : ['ok' => false, 'error' => 'not_found'];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'company.realign_by_assignee' || $flowHookAction === 'company.realign_by_assignee_undo') {
    require_once __DIR__ . '/src/company_realign.php';
    $result = function_exists('flow_company_realign_dispatch')
        ? flow_company_realign_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400, 'sent' => 0, 'would_send' => false];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'mail.send_system') {
    require_once __DIR__ . '/src/mail_system.php';
    $result = flow_mail_system_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    if (isset($result['retry_after'])) {
        header('Retry-After: ' . (int) $result['retry_after']);
        unset($result['retry_after']);
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'inkorg.body') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = function_exists('flow_inkorg_hook')
            ? flow_inkorg_hook(is_array($input) ? $input : ['action' => 'inkorg.body'])
            : ['ok' => false, 'error' => 'not_found'];
        $status = (int) ($result['status'] ?? 0);
        unset($result['status']);
        if ($status < 400 || $status > 599) {
            $status = !empty($result['ok']) ? 200 : ((string) ($result['error'] ?? '') === 'not_found' ? 404 : 400);
        }
        http_response_code($status);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $result = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException && $e->getMessage() === 'SQL saknas') {
            http_response_code(503);
            $result = ['ok' => false, 'error' => 'SQL saknas'];
        } else {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('inkorg.body', $e::class . ': ' . $e->getMessage());
            }
            http_response_code(500);
            $result = ['ok' => false, 'error' => 'hook_failed', 'reason' => $e::class];
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'inkorg.relink_missing') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.', 'sent' => 0, 'would_send' => false]);
        exit;
    }
    $result = function_exists('flow_inkorg_relink_missing')
        ? flow_inkorg_relink_missing(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['inbox.history_export', 'inkorg.history_export'], true)) {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (!is_array($input)) {
        $input = [];
    }
    $input['action'] = 'inbox.history_export';
    $result = function_exists('flow_inkorg_hook')
        ? flow_inkorg_hook($input)
        : ['ok' => false, 'error' => 'not_found', 'status' => 400];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (str_starts_with($flowHookAction, 'inkorg.')) {
    $flowHookAction = 'inbox.' . substr($flowHookAction, 7);
    $input['action'] = $flowHookAction;
}
if ($flowHookAction === 'kontakter.dubbletter') {
    $flowHookAction = 'kontakter.dedupe';
    $input['action'] = $flowHookAction;
}
if (in_array($flowHookAction, ['kontakter.stats', 'kontakter.text_export', 'kontakter.mailbox_export'], true)) {
    $result = function_exists('flow_kontakter_export_dispatch')
        ? flow_kontakter_export_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'booking.move_mail_test' || $flowHookAction === 'booking.move_test' || $flowHookAction === 'booking.move_queue_clear' || $flowHookAction === 'booking.create_test' || $flowHookAction === 'booking.delete_test') {
    if ($flowHookAction === 'booking.create_test') {
        $result = function_exists('flow_booking_create_test_dispatch')
            ? flow_booking_create_test_dispatch($store, is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'booking.delete_test') {
        $result = function_exists('flow_booking_delete_test_dispatch')
            ? flow_booking_delete_test_dispatch($store, is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'booking.move_queue_clear') {
        $result = function_exists('flow_booking_move_queue_clear_dispatch')
            ? flow_booking_move_queue_clear_dispatch($store, is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'booking.move_test') {
        $result = function_exists('flow_booking_move_test_dispatch')
            ? flow_booking_move_test_dispatch($store, is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } else {
        $result = function_exists('flow_booking_move_mail_test_dispatch')
            ? flow_booking_move_mail_test_dispatch($store, is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'bookings.unlinked_for_contacts' || $flowHookAction === 'bookings.link_order' || $flowHookAction === 'bookings.link_order_undo') {
    require_once __DIR__ . '/src/bookings_link_order.php';
    $result = function_exists('flow_bookings_link_dispatch')
        ? flow_bookings_link_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'bookings.delete_one' || $flowHookAction === 'bookings.delete_one_undo') {
    require_once __DIR__ . '/src/bookings_delete_one.php';
    $result = function_exists('flow_bookings_delete_one_dispatch')
        ? flow_bookings_delete_one_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'flags.get' || $flowHookAction === 'flags.set') {
    require_once __DIR__ . '/src/flags.php';
    $result = $flowHookAction === 'flags.get'
        ? flow_flags_get_dispatch(is_array($input) ? $input : [])
        : flow_flags_set_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'auth.logout_all') {
    $result = function_exists('flow_auth_logout_all_dispatch')
        ? flow_auth_logout_all_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.backend_set' || $flowHookAction === 'settings.contacts_sole') {
    if ($flowHookAction === 'data.backend_set') {
        $result = function_exists('flow_data_backend_set_dispatch')
            ? flow_data_backend_set_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } else {
        $result = function_exists('flow_contacts_sole_setting_dispatch')
            ? flow_contacts_sole_setting_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.inkorg_contact_link') {
    require_once __DIR__ . '/src/data_cutover_all.php';
    require_once __DIR__ . '/src/inkorg_contact_link.php';
    $result = flow_inkorg_contact_link_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.storage_status') {
    $result = function_exists('flow_data_storage_status_dispatch')
        ? flow_data_storage_status_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.migrate_types') {
    $result = function_exists('flow_data_migrate_types_dispatch')
        ? flow_data_migrate_types_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.cutover_all' || $flowHookAction === 'data.rollback_type' || $flowHookAction === 'data.restore_doc' || $flowHookAction === 'data.inkorg_counts' || $flowHookAction === 'data.inkorg_page_compare' || $flowHookAction === 'data.inkorg_probe' || $flowHookAction === 'diag.mina' || $flowHookAction === 'data.set_storage') {
    require_once __DIR__ . '/src/data_cutover_all.php';
    if ($flowHookAction === 'data.rollback_type') {
        $result = flow_cutover_rollback_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'data.restore_doc') {
        $result = flow_cutover_restore_doc_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'data.inkorg_counts') {
        $result = flow_cutover_inkorg_counts_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'data.inkorg_page_compare') {
        $result = flow_cutover_inkorg_page_compare_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'data.inkorg_probe') {
        $result = flow_cutover_inkorg_probe_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'diag.mina') {
        $result = flow_diag_mina_dispatch(is_array($input) ? $input : []);
    } elseif ($flowHookAction === 'data.set_storage') {
        $result = flow_cutover_set_storage_dispatch(is_array($input) ? $input : []);
    } else {
        $result = flow_cutover_all_dispatch(is_array($input) ? $input : []);
    }
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.migrate_all' || $flowHookAction === 'data.job_status' || $flowHookAction === 'data.job_cancel') {
    require_once __DIR__ . '/src/data_jobs.php';
    if ($flowHookAction === 'data.job_status' || $flowHookAction === 'data.job_cancel') {
        $result = $flowHookAction === 'data.job_cancel'
            ? flow_data_job_cancel_dispatch(is_array($input) ? $input : [])
            : flow_data_job_status_dispatch(is_array($input) ? $input : []);
        $status = (int) ($result['status'] ?? 200);
        unset($result['status']);
        http_response_code($status);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $result = flow_data_migrate_dispatch(is_array($input) ? $input : []);
    flow_data_job_respond($result);
}
if ($flowHookAction === 'deploy.flag_status') {
    require_once __DIR__ . '/src/deploy_guard.php';
    $result = flow_deploy_flag_status_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'migrate.backup' || $flowHookAction === 'migrate.restore_verify') {
    require_once __DIR__ . '/src/migrate/backup.php';
    $result = $flowHookAction === 'migrate.restore_verify'
        ? flow_migrate_restore_verify_dispatch(is_array($input) ? $input : [])
        : flow_migrate_backup_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['purchases.sql_migrate', 'purchases.sql_verify', 'purchases.sql_cutover'], true) && flow_ext_catalog_has('inkop')) {
    require_once __DIR__ . '/src/purchase_sql_migrate.php';
    $result = flow_purchases_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'data.inkorg_contact_create' || $flowHookAction === 'data.inkorg_contact_create_undo') {
    require_once __DIR__ . '/src/contacts_tools/ToolsApi.php';
    $result = flow_contacts_tools_api($flowHookAction, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'calendar_log.sql_resync') {
    require_once __DIR__ . '/src/calendar_log_sql.php';
    $result = flow_calendar_log_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'inkorg_views.sql_resync') {
    require_once __DIR__ . '/src/inkorg_views_sql.php';
    $result = flow_inkorg_views_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['ordrar_deleted.sql_migrate', 'ordrar_deleted.sql_verify', 'ordrar_deleted.sql_cutover'], true)) {
    require_once __DIR__ . '/src/ordrar_deleted_sql_migrate.php';
    $result = flow_ordrar_deleted_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['biz_doc.sql_migrate', 'biz_doc.sql_verify', 'biz_doc.sql_cutover'], true)) {
    require_once __DIR__ . '/src/biz_doc_sql_migrate.php';
    $result = flow_biz_doc_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['kontakter.sql_migrate', 'kontakter.sql_verify', 'kontakter.sql_cutover'], true)) {
    $result = function_exists('flow_kontakter_sql_dispatch')
        ? flow_kontakter_sql_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['gi_loans.sql_migrate', 'gi_loans.sql_verify', 'gi_loans.sql_cutover'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Okänd åtgärd.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['store.sql_migrate', 'store.sql_verify', 'store.sql_cutover'], true)) {
    require_once __DIR__ . '/src/store_sql_migrate.php';
    $result = flow_store_sql_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'kontakter.owner_replace') {
    require_once __DIR__ . '/src/kontakter_owner_replace.php';
    $result = function_exists('flow_kontakter_owner_replace_dispatch')
        ? flow_kontakter_owner_replace_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'kontakter.split_city' || $flowHookAction === 'kontakter.split_city_undo') {
    $flowSplitCityFile = __DIR__ . '/src/kontakter_split_city.php';
    if (is_file($flowSplitCityFile)) {
        require_once $flowSplitCityFile;
    }
    $result = function_exists('flow_kontakter_split_city_dispatch')
        ? flow_kontakter_split_city_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'kontakter.set_place') {
    require_once __DIR__ . '/src/kontakter_set_place.php';
    $result = function_exists('flow_kontakter_set_place_dispatch')
        ? flow_kontakter_set_place_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'contacts.set_phone' || $flowHookAction === 'contacts.set_phone_undo') {
    require_once __DIR__ . '/src/contacts_set_phone.php';
    $result = function_exists('flow_contacts_set_phone_dispatch')
        ? flow_contacts_set_phone_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'contacts.field_source') {
    require_once __DIR__ . '/src/contacts_field_source.php';
    $result = function_exists('flow_contacts_field_source_dispatch')
        ? flow_contacts_field_source_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($flowHookAction === 'contacts.merge_runs' || $flowHookAction === 'rows.keys') {
    require_once __DIR__ . '/src/hook_readonly_keys.php';
    $result = function_exists('flow_hook_readonly_dispatch')
        ? flow_hook_readonly_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['kontakter.sole', 'snapshots.counts', 'kontakter.sole_verify', 'kontakter.sole_undo', 'kontakter.sole_undo_rows', 'kontakter.sole_fill_empty', 'kontakter.sole_resnapshot', 'kontakter.sole_snapshot_diff', 'kontakter.pnr_ambiguous_resolve', 'kontakter.pnr_ambiguous_list', 'kontakter.pnr_fix', 'kontakter.owner_pnr_fill', 'kontakter.link_compare', 'kontakter.sole_paint_resolve', 'kontakter.gap_fill', 'kontakter.strict_report', 'kontakter.restore_contact_from_backup', 'kontakter.prune_orphan', 'contacts.sole_audit', 'contacts.link_backfill', 'contacts.link_backfill_undo', 'contacts.link_missing_core', 'contacts.link_missing_core_undo', 'contacts.link_by_email', 'contacts.link_by_email_undo', 'contacts.link_diag', 'contacts.link_inkorg_from_reminder', 'contacts.link_inkorg_from_reminder_undo', 'contacts.name_source', 'contacts.name_candidates', 'contacts.fill_name', 'contacts.fill_name_undo', 'inbox.link_contacts', 'inbox.link_contacts_undo', 'inbox.link_verify', 'inbox.contacts_from_threads', 'inbox.contacts_from_threads_undo', 'contacts.merge_duplicates', 'contacts.merge_duplicates_undo', 'contacts.normalize_addresses', 'contacts.normalize_addresses_undo', 'contacts.inbox_strip', 'contacts.inbox_strip_undo', 'contacts.copies_strip', 'contacts.copies_strip_undo', 'contacts.drop_customer_fields_undo', 'contacts.customers_contact_key', 'contacts.customers_contact_key_undo', 'contacts.solkampanj_link', 'snapshots.audit', 'snapshots.backfill', 'snapshots.backfill_undo'], true)) {
    $result = function_exists('flow_contacts_sole_dispatch')
        ? flow_contacts_sole_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (in_array($flowHookAction, ['kontakter.link', 'kontakter.link_report', 'kontakter.link_audit', 'kontakter.prune', 'kontakter.dedupe', 'kontakter.email_merge_same', 'kontakter.dedupe_log', 'kontakter.migrate_inbox_contacts', 'kontakter.address_import', 'kontakter.name_address_backfill', 'kontakter.name_address_explain', 'kontakter.find', 'kontakter.import_new', 'kontakter.relink_case', 'kontakter.conflicts', 'kontakter.conflicts_undo', 'kontakter.email_dupes', 'kontakter.email_merge', 'kontakter.email_unique_index', 'kontakter.backfill_undo', 'kontakter.apply_suggestions', 'kontakter.set_region_bulk'], true)) {
    if (in_array($flowHookAction, ['kontakter.backfill_undo', 'kontakter.apply_suggestions', 'kontakter.set_region_bulk'], true)) {
        $flowBackfillFile = __DIR__ . '/src/kontakter_backfill.php';
        if (is_file($flowBackfillFile)) {
            require_once $flowBackfillFile;
        }
        $result = function_exists('flow_kontakter_backfill_dispatch')
            ? flow_kontakter_backfill_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.conflicts' || $flowHookAction === 'kontakter.conflicts_undo') {
        require_once __DIR__ . '/src/kontakter_conflicts.php';
        $result = function_exists('flow_kontakter_conflicts_dispatch')
            ? flow_kontakter_conflicts_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
        if ($flowHookAction === 'kontakter.conflicts') {
            require_once __DIR__ . '/src/data_jobs.php';
            flow_data_job_respond($result);
        }
    } elseif ($flowHookAction === 'kontakter.import_new') {
        require_once __DIR__ . '/src/kontakter_import_new.php';
        $result = function_exists('flow_kontakter_import_new_dispatch')
            ? flow_kontakter_import_new_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif (in_array($flowHookAction, ['kontakter.email_dupes', 'kontakter.email_merge', 'kontakter.email_unique_index'], true)) {
        require_once __DIR__ . '/src/kontakter_email_key.php';
        $result = function_exists('flow_email_key_dispatch')
            ? flow_email_key_dispatch($flowHookAction, $input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.relink_case') {
        require_once __DIR__ . '/src/kontakter_relink_case.php';
        $result = function_exists('flow_kontakter_relink_case_dispatch')
            ? flow_kontakter_relink_case_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.address_import') {
        require_once __DIR__ . '/src/kontakter_address_import.php';
        $result = function_exists('flow_kontakter_address_import_dispatch')
            ? flow_kontakter_address_import_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.find') {
        require_once __DIR__ . '/src/kontakter_name_address.php';
        $result = function_exists('flow_kontakter_find_dispatch')
            ? flow_kontakter_find_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.name_address_explain') {
        require_once __DIR__ . '/src/kontakter_name_address.php';
        $result = function_exists('flow_kontakter_name_address_explain_dispatch')
            ? flow_kontakter_name_address_explain_dispatch($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($flowHookAction === 'kontakter.name_address_backfill') {
        require_once __DIR__ . '/src/kontakter_name_address.php';
        $flowNameAddressDone = false;
        register_shutdown_function(static function () use (&$flowNameAddressDone): void {
            if ($flowNameAddressDone) {
                return;
            }
            $err = error_get_last();
            if (!is_array($err) || !in_array((int) ($err['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }
            $message = trim((string) ($err['message'] ?? ''));
            if (function_exists('flow_name_address_log_failure')) {
                flow_name_address_log_failure($message !== '' ? $message : 'okänt fel');
            }
        });
        try {
            $result = function_exists('flow_kontakter_name_address_backfill_dispatch')
                ? flow_kontakter_name_address_backfill_dispatch($input)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            $flowNameAddressDone = true;
        } catch (Throwable $e) {
            $flowNameAddressDone = true;
            if (function_exists('flow_name_address_log_failure')) {
                flow_name_address_log_failure($e::class . ': ' . $e->getMessage());
            }
            $result = ['ok' => false, 'error' => 'name_address_backfill avbröts.', 'status' => 500, 'sent' => 0];
        }
    } elseif ($flowHookAction === 'kontakter.migrate_inbox_contacts' && function_exists('flow_kontakter_migrate_inbox_dispatch')) {
        $result = flow_kontakter_migrate_inbox_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.dedupe_log' && function_exists('flow_kontakter_dedupe_log_dispatch')) {
        $result = flow_kontakter_dedupe_log_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.email_merge_same' && function_exists('flow_kontakter_email_merge_same_dispatch')) {
        $result = flow_kontakter_email_merge_same_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.dedupe' && function_exists('flow_kontakter_dedupe_dispatch')) {
        $result = flow_kontakter_dedupe_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.prune' && function_exists('flow_kontakter_prune_dispatch')) {
        $result = flow_kontakter_prune_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.link_audit' && function_exists('flow_kontakter_link_audit_dispatch')) {
        $result = flow_kontakter_link_audit_dispatch($input);
    } elseif ($flowHookAction === 'kontakter.link_report' && function_exists('flow_kontakter_link_report_dispatch')) {
        $result = flow_kontakter_link_report_dispatch($input);
    } elseif (function_exists('flow_kontakter_link_dispatch')) {
        $result = flow_kontakter_link_dispatch($input);
    } else {
        $result = ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'db.conn_stats') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_pdo_conn_stats_hook')
        ? flow_pdo_conn_stats_hook()
        : ['ok' => false, 'error' => 'not_found'];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'queue.job_size_status') {
    $result = function_exists('flow_queue_size_status_dispatch')
        ? flow_queue_size_status_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'queue.purge_done_jobs') {
    $result = function_exists('flow_queue_purge_done_jobs_dispatch')
        ? flow_queue_purge_done_jobs_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'utskick.sns_status' || $flowHookAction === 'notiser.nonadmin_saves_status') {
    require_once __DIR__ . '/src/utskick_status.php';
    $result = flow_utskick_status_dispatch($flowHookAction, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fellogg.github_status' || $flowHookAction === 'fellogg.webhook_test') {
    require_once __DIR__ . '/src/fellogg_webhook.php';
    $result = flow_fellogg_hook_dispatch($flowHookAction, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (str_starts_with($flowHookAction, 'tenants.')) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Not available in open-source edition.']);
    exit;
}

if ($flowHookAction === 'tenants.company_key_default') {
    require_once __DIR__ . '/src/tenants/company_key_hook.php';
    $result = flow_company_key_hook_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'tenants.ses_inbound_put') {
    require_once __DIR__ . '/src/tenants/ses_inbound_hook.php';
    $result = flow_ses_inbound_hook_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'auth.login_email_release') {
    require_once __DIR__ . '/src/users/LoginEmailReleaseHook.php';
    $result = flow_login_email_release_hook_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'tenants.web_host_set') {
    require_once __DIR__ . '/src/tenants/web_host_hook.php';
    $result = flow_web_host_hook_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'tenants.kund_vard_backfill') {
    require_once __DIR__ . '/src/tenants/kund_vard_hook.php';
    $result = flow_kund_vard_hook_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'mail_queue.list' || $flowHookAction === 'mail_queue.pause' || $flowHookAction === 'mail_queue.enable' || $flowHookAction === 'mail_queue.release') {
    $in = is_array($input) ? $input : [];
    if (function_exists('flow_mail_queue_hook_dispatch')) {
        $packed = flow_mail_queue_hook_dispatch($flowHookAction, $in);
        $http = (int) ($packed['http'] ?? 200);
        if ($http !== 200) {
            http_response_code($http);
        }
        $result = is_array($packed['body'] ?? null) ? $packed['body'] : ['ok' => false, 'error' => 'not_found'];
    } elseif (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        $result = ['ok' => false, 'error' => 'Fel token.'];
    } elseif ($flowHookAction === 'mail_queue.list') {
        $result = ['ok' => false, 'error' => 'not_found', 'read_only' => true];
    } else {
        $result = ['ok' => false, 'error' => 'not_found'];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'send_guard.queue_diag') {
    if (!function_exists('flow_send_guard_diag_authorized') || !flow_send_guard_diag_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.', 'read_only' => true]);
        exit;
    }
    $result = function_exists('flow_send_guard_queue_diag_hook')
        ? flow_send_guard_queue_diag_hook(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'not_found', 'read_only' => true];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'send_guard.peek') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_send_guard_peek_hook')
        ? flow_send_guard_peek_hook(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'not_found', 'read_only' => true];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'send_guard.replay_one') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_send_guard_replay_one_hook')
        ? flow_send_guard_replay_one_hook(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'not_found', 'sent' => 0];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'send_guard.stats') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_send_guard_stats_hook')
        ? flow_send_guard_stats_hook(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'not_found'];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'send_guard.status' || $flowHookAction === 'send_guard.reset') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    if ($flowHookAction === 'send_guard.reset') {
        $result = function_exists('flow_send_guard_reset_hook')
            ? flow_send_guard_reset_hook(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'not_found'];
    } else {
        $result = function_exists('flow_send_guard_status_hook')
            ? flow_send_guard_status_hook(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'not_found'];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'notiser.list') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_notiser_list') ? flow_notiser_list() : ['ok' => false, 'error' => 'not_found'];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.deleted_audit' && function_exists('flow_reminders_deleted_audit_dispatch')) {
    $result = flow_reminders_deleted_audit_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.restore_from_backup' && function_exists('flow_reminders_restore_from_backup_dispatch')) {
    $result = flow_reminders_restore_from_backup_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.restore_undo' && function_exists('flow_reminders_restore_undo_dispatch')) {
    $result = flow_reminders_restore_undo_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminder.get_due' && function_exists('flow_reminder_get_due_dispatch')) {
    $result = flow_reminder_get_due_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.snooze_audit' && function_exists('flow_reminders_snooze_audit_dispatch')) {
    $result = flow_reminders_snooze_audit_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.lookup_hsi' && function_exists('flow_reminders_lookup_hsi_dispatch')) {
    $result = flow_reminders_lookup_hsi_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminders.strip_hs_links' && function_exists('flow_reminders_strip_hs_links_dispatch')) {
    $result = flow_reminders_strip_hs_links_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (
    ($flowHookAction === 'reminders.dedupe_existing' || $flowHookAction === 'reminders.dedupe_undo' || $flowHookAction === 'reminders.get')
    && function_exists('flow_reminders_dedupe_dispatch')
) {
    $result = flow_reminders_dedupe_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'reminder.delete_test') {
    require_once __DIR__ . '/src/reminder_delete_test.php';
    $result = function_exists('flow_reminder_delete_test_dispatch')
        ? flow_reminder_delete_test_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'secrets.migrate') {
    // Hemligheter till tenant_secrets. dry och check läser bara; write kräver mode=write. Svaret har bara metadata.
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    require_once __DIR__ . '/src/tenant_secrets_migrate.php';
    $result = flow_secrets_migrate_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'json.inventory') {
    require_once __DIR__ . '/src/json_trash.php';
    $result = function_exists('flow_json_inventory_dispatch')
        ? flow_json_inventory_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'json.trash_unused') {
    require_once __DIR__ . '/src/json_trash.php';
    $result = function_exists('flow_json_trash_unused_dispatch')
        ? flow_json_trash_unused_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (str_starts_with($flowHookAction, 'calendar.') && function_exists('flow_outlook_hook')) {
    if (!flow_outlook_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_outlook_hook($store, is_array($input) ? $input : []);
        $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
        unset($result['status']);
        http_response_code($status);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $result = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable) {
        http_response_code(400);
        $result = ['ok' => false, 'error' => 'Kalendersynken gick inte att köra.'];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.schablon_check' && function_exists('flow_ordrar_schablon_check_dispatch')) {
    $result = flow_ordrar_schablon_check_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (
    $flowHookAction === 'ordrar.state_sources'
    || $flowHookAction === 'ordrar.get'
    || $flowHookAction === 'ordrar.rebuild_state'
) {
    require_once __DIR__ . '/src/ordrar_restore_state.php';
    $result = function_exists('flow_ordrar_state_sources_dispatch')
        ? flow_ordrar_state_sources_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.restore_state_from_snapshot' || $flowHookAction === 'ordrar.restore_state_undo') {
    require_once __DIR__ . '/src/ordrar_restore_state.php';
    $result = function_exists('flow_ordrar_restore_state_dispatch')
        ? flow_ordrar_restore_state_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.restore_from_snapshot' && function_exists('flow_ordrar_restore_from_snapshot_dispatch')) {
    $result = flow_ordrar_restore_from_snapshot_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.restore_undo' && function_exists('flow_ordrar_restore_undo_dispatch')) {
    $result = flow_ordrar_restore_undo_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.missing_report' && function_exists('flow_ordrar_missing_report_dispatch')) {
    $result = flow_ordrar_missing_report_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.delete_audit' && function_exists('flow_ordrar_delete_audit_dispatch')) {
    $result = flow_ordrar_delete_audit_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.supplier_lines_recompute' && function_exists('flow_ordrar_supplier_lines_recompute_dispatch')) {
    $result = flow_ordrar_supplier_lines_recompute_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.blank_scan' && function_exists('flow_ordrar_blank_scan_dispatch')) {
    $result = flow_ordrar_blank_scan_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.clear_stale_leverans_error' && function_exists('flow_ordrar_clear_stale_leverans_error_dispatch')) {
    $result = flow_ordrar_clear_stale_leverans_error_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fullmakt_preview') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'ordrar.fullmakt_preview',
            'dry' => 1,
            'sent' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $input['dry'] = 1;
    $result = function_exists('flow_ellevio_fullmakt_preview_dispatch')
        ? flow_ellevio_fullmakt_preview_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'ordrar.fullmakt_preview', 'dry' => 1, 'sent' => false, 'status' => 400];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fullmakt_test_send') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'ordrar.fullmakt_test_send',
            'dry' => 1,
            'sent' => false,
            'test' => 1,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $result = function_exists('flow_ellevio_fullmakt_test_send_dispatch')
        ? flow_ellevio_fullmakt_test_send_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'ordrar.fullmakt_test_send', 'dry' => 1, 'sent' => false, 'test' => 1, 'status' => 400];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.branch_alp_test_send') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'ordrar.branch_alp_test_send',
            'dry' => 1,
            'sent' => false,
            'test' => 1,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (function_exists('flow_ext_require')) {
        flow_ext_require('branch_alp.php');
    }
    $result = function_exists('flow_branch_alp_test_send_dispatch')
        ? flow_branch_alp_test_send_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'ordrar.branch_alp_test_send', 'dry' => 1, 'sent' => false, 'test' => 1, 'status' => 400];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fullmakt.installer_address') {
    require_once __DIR__ . '/fullmakt/lib/bootstrap.php';
    require_once __DIR__ . '/fullmakt/lib/store.php';
    require_once __DIR__ . '/fullmakt/lib/document.php';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'fullmakt.installer_address',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    try {
        $result = function_exists('fullmakt_installer_address_dispatch')
            ? fullmakt_installer_address_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'fullmakt.installer_address', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'status' => 400];
        $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
        unset($result['status']);
        http_response_code($status);
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('fullmakt.installer_address', $e);
        }
        http_response_code(500);
        $result = [
            'ok' => false,
            'error' => function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.',
            'action' => 'fullmakt.installer_address',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fullmakt.docs_status') {
    require_once __DIR__ . '/src/fullmakt_docs_status.php';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'fullmakt.docs_status',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    try {
        $result = function_exists('flow_fullmakt_docs_status_dispatch')
            ? flow_fullmakt_docs_status_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'fullmakt.docs_status', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'status' => 400];
        $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
        unset($result['status']);
        http_response_code($status);
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('fullmakt.docs_status', $e);
        }
        http_response_code(500);
        $result = [
            'ok' => false,
            'error' => function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.',
            'action' => 'fullmakt.docs_status',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fullmakt.public_probe') {
    require_once __DIR__ . '/src/fullmakt_public_probe.php';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'fullmakt.public_probe',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    try {
        $result = function_exists('flow_fullmakt_public_probe_dispatch')
            ? flow_fullmakt_public_probe_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'action' => 'fullmakt.public_probe', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'status' => 400];
        $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
        unset($result['status']);
        http_response_code($status);
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('fullmakt.public_probe', $e);
        }
        http_response_code(500);
        $result = [
            'ok' => false,
            'error' => function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.',
            'action' => 'fullmakt.public_probe',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
        ];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.backfill' && function_exists('flow_ordrar_backfill_dispatch')) {
    $result = flow_ordrar_backfill_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'order_owner_backfill' && function_exists('flow_ordrar_order_owner_backfill_dispatch')) {
    $result = flow_ordrar_order_owner_backfill_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'contacts.address_recheck' && function_exists('flow_contacts_address_recheck_dispatch')) {
    $result = flow_contacts_address_recheck_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.pnr_owner_backfill' && function_exists('flow_ordrar_pnr_owner_backfill_dispatch')) {
    $result = flow_ordrar_pnr_owner_backfill_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.lm_refetch' && function_exists('flow_ordrar_lm_refetch_dispatch')) {
    $result = flow_ordrar_lm_refetch_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.lm_lookup' && function_exists('flow_ordrar_lm_lookup_dispatch')) {
    $result = flow_ordrar_lm_lookup_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'lm.address_probe') {
    $flowLmPaidFile = __DIR__ . '/src/lm_paid.php';
    if (is_file($flowLmPaidFile)) {
        require_once $flowLmPaidFile;
    }
    $result = function_exists('flow_lm_address_probe_dispatch')
        ? flow_lm_address_probe_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'lm.usage_stats') {
    $flowLmPaidFile = __DIR__ . '/src/lm_paid.php';
    if (is_file($flowLmPaidFile)) {
        require_once $flowLmPaidFile;
    }
    $result = function_exists('flow_lm_usage_stats_dispatch')
        ? flow_lm_usage_stats_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'lm.mismatch_scan' || $flowHookAction === 'rot.lm_cache_suspects') {
    require_once __DIR__ . '/src/address_lookup.php';
    $result = function_exists('flow_lm_mismatch_scan_dispatch')
        ? flow_lm_mismatch_scan_dispatch(is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_lm_mismatch_scrub')) {
        $scrubbed = flow_lm_mismatch_scrub($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'lm.queue_requeue_budget') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Not available in open-source edition.']);
    exit;
}

if ($flowHookAction === 'order.find' && function_exists('flow_order_find_dispatch')) {
    $result = flow_order_find_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'order.fastighet_refresh' && function_exists('flow_order_fastighet_refresh_dispatch')) {
    $result = flow_order_fastighet_refresh_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.applicants_repair' && function_exists('flow_ordrar_applicants_repair_dispatch')) {
    $result = flow_ordrar_applicants_repair_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'order.fastighet_undo' && function_exists('flow_order_fastighet_undo_dispatch')) {
    $result = flow_order_fastighet_undo_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fastighet_probe' && function_exists('flow_ordrar_fastighet_probe_dispatch')) {
    $result = flow_ordrar_fastighet_probe_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fastighet_scan' && function_exists('flow_ordrar_fastighet_scan_dispatch')) {
    $result = flow_ordrar_fastighet_scan_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.bekrafta_blockers' && function_exists('flow_ordrar_bekrafta_blockers_dispatch')) {
    $result = flow_ordrar_bekrafta_blockers_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.bekrafta_fill' && function_exists('flow_ordrar_bekrafta_fill_dispatch')) {
    $result = flow_ordrar_bekrafta_fill_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.owner_delete' && function_exists('flow_owner_delete_dispatch')) {
    $result = flow_owner_delete_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.owner_pick_align' && function_exists('flow_owner_pick_align_dispatch')) {
    $result = flow_owner_pick_align_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.set_fastighet' && function_exists('flow_ordrar_set_fastighet_dispatch')) {
    $result = flow_ordrar_set_fastighet_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.lm_candidates' && function_exists('flow_ordrar_lm_candidates_dispatch')) {
    $result = flow_ordrar_lm_candidates_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.set_owners' && function_exists('flow_ordrar_set_owners_dispatch')) {
    $result = flow_ordrar_set_owners_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.sync_owner_pnr' || $flowHookAction === 'ordrar.fortnox_rerun' || $flowHookAction === 'ordrar.fortnox_check') {
    require_once __DIR__ . '/src/kontakter.php';
    require_once __DIR__ . '/src/contacts_sole.php';
    require_once __DIR__ . '/src/ordrar_fortnox.php';
}

if ($flowHookAction === 'ordrar.sync_owner_pnr' && function_exists('flow_ordrar_sync_owner_pnr_dispatch')) {
    $result = flow_ordrar_sync_owner_pnr_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.solkoll_ny' && flow_ext_module_active('solkoll.php') && function_exists('flow_solkoll_ny_dispatch')) {
    $result = flow_solkoll_ny_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fortnox_rerun' && function_exists('flow_ordrar_fortnox_rerun_dispatch')) {
    $result = flow_ordrar_fortnox_rerun_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.fortnox_check' && function_exists('flow_ordrar_fortnox_check_dispatch')) {
    $result = flow_ordrar_fortnox_check_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($result);
        if (is_array($scrubbed)) {
            $result = $scrubbed;
        }
    }
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'ordrar.set_mobil' && function_exists('flow_ordrar_set_mobil_dispatch')) {
    $result = flow_ordrar_set_mobil_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (
    ($flowHookAction === 'reminder.set_owner' || $flowHookAction === 'reminder.set_address' || $flowHookAction === 'reminder.set_email' || $flowHookAction === 'reminder.create_manual' || $flowHookAction === 'reminders.zero_id_check')
    && function_exists('flow_reminder_admin_dispatch')
) {
    $result = flow_reminder_admin_dispatch($store, is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? 200);
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'system.disk') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_system_disk') ? flow_system_disk() : ['ok' => false, 'error' => 'not_found'];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'sys.health') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_sys_health') ? flow_sys_health() : ['ok' => false, 'error' => 'not_found', 'read_only' => true];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'sms.reminder_preview') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.', 'dry' => 1, 'read_only' => true]);
        exit;
    }
    $input['dry'] = 1;
    $result = function_exists('flow_sms_reminder_preview_dispatch')
        ? flow_sms_reminder_preview_dispatch($store, is_array($input) ? $input : [])
        : ['ok' => false, 'error' => 'Okänd åtgärd.', 'dry' => 1, 'read_only' => true, 'status' => 400];
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'notes.import' || $flowHookAction === 'sms.import') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = $flowHookAction === 'notes.import'
        ? flow_notes_import_dispatch(is_array($input) ? $input : [])
        : flow_sms_import_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'offer.send_branch' && function_exists('flow_offer_send_branch') && function_exists('flow_inkorg_hook_authorized')) {
    if (!flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_offer_send_branch($input);
        http_response_code(!empty($result['ok']) ? 200 : 400);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $result = ['ok' => false, 'error' => $e->getMessage()];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'inbox.fortnox_kunder') {
    require_once __DIR__ . '/src/inkorg_fortnox_kunder.php';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_inkorg_fortnox_kunder(is_array($input) ? $input : []);
    } catch (Throwable) {
        $result = ['ok' => false, 'error' => 'Kundlistan gick inte att hämta.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'users.auth_diag') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = function_exists('flow_auth_diag')
            ? flow_auth_diag()
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('users', 'auth diag failed');
        }
        $result = ['ok' => false, 'error' => 'Inloggningen kunde inte beskrivas.', 'status' => 400];
    }
    unset($result['code'], $result['hash'], $result['hashes'], $result['password'], $result['secret'], $result['path']);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'users.add_restricted') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $restrictedIn = is_array($input) ? $input : [];
    try {
        $result = function_exists('flow_restricted_add')
            ? flow_restricted_add($restrictedIn)
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('users', 'restricted user create failed');
        }
        $result = ['ok' => false, 'error' => 'Användaren kunde inte skapas.', 'status' => 400];
    }
    if (function_exists('flow_restricted_scrub')) {
        $result = flow_restricted_scrub($result, (string) ($restrictedIn['code'] ?? ''));
    }
    unset($result['code'], $result['hash'], $result['password'], $result['secret']);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'solkampanj.import') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = function_exists('flow_solkampanj_import_dispatch')
            ? flow_solkampanj_import_dispatch(is_array($input) ? $input : [])
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('solkampanj', $e->getMessage());
        }
        $result = ['ok' => false, 'error' => 'Importen gick inte att läsa.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'solkampanj.list_stats' || $flowHookAction === 'solkampanj.exclude') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $solIn = is_array($input) ? $input : [];
        if ($flowHookAction === 'solkampanj.list_stats' && function_exists('flow_solkampanj_list_stats')) {
            $result = flow_solkampanj_list_stats();
        } elseif ($flowHookAction === 'solkampanj.exclude' && function_exists('flow_solkampanj_exclude')) {
            $result = flow_solkampanj_exclude($solIn);
        } else {
            $result = ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('solkampanj', $e->getMessage());
        }
        $result = ['ok' => false, 'error' => 'Solkampanjen svarade inte.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'solkampanj.test_send' || $flowHookAction === 'solkampanj.test_send_battery' || $flowHookAction === 'solkampanj.test_consumed' || $flowHookAction === 'solkampanj.reset_pending') {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $solIn = is_array($input) ? $input : [];
        if ($flowHookAction === 'solkampanj.test_send' && function_exists('flow_solkampanj_test_send')) {
            $result = flow_solkampanj_test_send($solIn, function_exists('flow_solkampanj_actor') ? flow_solkampanj_actor() : '');
        } elseif ($flowHookAction === 'solkampanj.test_send_battery' && function_exists('flow_solkampanj_test_send_battery')) {
            $result = flow_solkampanj_test_send_battery($solIn, function_exists('flow_solkampanj_actor') ? flow_solkampanj_actor() : '');
        } elseif ($flowHookAction === 'solkampanj.test_consumed' && function_exists('flow_solkampanj_test_consumed')) {
            $result = flow_solkampanj_test_consumed($solIn);
        } elseif ($flowHookAction === 'solkampanj.reset_pending' && function_exists('flow_solkampanj_reset_pending')) {
            $result = flow_solkampanj_reset_pending($solIn);
        } else {
            $result = ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
        }
    } catch (InvalidArgumentException $e) {
        $result = ['ok' => false, 'error' => $e->getMessage(), 'status' => 422];
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('solkampanj', $e->getMessage());
        }
        $result = ['ok' => false, 'error' => 'Solkampanjen svarade inte.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fortnox.kund_fakturasummor') {
    require_once __DIR__ . '/src/fortnox_kund_fakturasummor.php';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_fortnox_kund_fakturasummor(is_array($input) ? $input : []);
    } catch (Throwable) {
        $result = ['ok' => false, 'error' => 'Fakturorna gick inte att hämta.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fortnox.invoices_read') {
    require_once __DIR__ . '/src/fortnox_invoices_read.php';
    if (!flow_fortnox_invoices_read_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_fortnox_invoices_read(is_array($input) ? $input : []);
    } catch (Throwable) {
        $result = ['ok' => false, 'error' => 'Fakturorna gick inte att hämta.', 'status' => 400];
    }
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($flowHookAction === 'fellogg.stats' && function_exists('flow_fellogg_stats')) || ($flowHookAction === 'fellogg.get' && function_exists('flow_fellogg_get'))) {
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $flowFelloggIn = is_array($input) ? $input : [];
    $flowFelloggOut = $flowHookAction === 'fellogg.get' ? flow_fellogg_get($flowFelloggIn) : flow_fellogg_stats($flowFelloggIn);
    echo json_encode($flowFelloggOut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'fnx_sandlada.protokoll') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Not available in open-source edition.']);
    exit;
}

if (($flowHookAction === 'remain.import' || $flowHookAction === 'remain.storage') && function_exists('flow_remain_import_dispatch')) {
    $result = $flowHookAction === 'remain.storage' && function_exists('flow_remain_storage_dispatch')
        ? flow_remain_storage_dispatch(is_array($input) ? $input : [])
        : flow_remain_import_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($flowHookAction === 'logs.import' || $flowHookAction === 'logs.dedupe') && function_exists('flow_log_import_dispatch')) {
    $result = $flowHookAction === 'logs.dedupe' && function_exists('flow_log_dedupe_dispatch')
        ? flow_log_dedupe_dispatch(is_array($input) ? $input : [])
        : flow_log_import_dispatch(is_array($input) ? $input : []);
    $status = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    unset($result['status']);
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($flowHookAction === 'inbox.quote_queue_legacy_count' && function_exists('flow_inkorg_hook_authorized')) {
    if (!flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    $result = function_exists('flow_inbox_quote_queue_legacy_count')
        ? flow_inbox_quote_queue_legacy_count()
        : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'total' => 0, 'companies' => ['hq' => 0, 'branch' => 0, 'other' => 0]];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ((str_starts_with($flowHookAction, 'inbox.') || $flowHookAction === 'offer.resend' || $flowHookAction === 'rebook.pending' || $flowHookAction === 'leads.product_recheck' || $flowHookAction === 'leads.reparse_place' || $flowHookAction === 'lead.contact_missing_status' || $flowHookAction === 'lead.contact_repair') && function_exists('flow_inkorg_hook_authorized')) {
    if (!flow_inkorg_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = function_exists('flow_inbox_hook_dispatch')
            ? flow_inbox_hook_dispatch(is_array($input) ? $input : [])
            : flow_inkorg_hook($input);
        $rawStatus = $result['status'] ?? null;
        $status = 0;
        if (is_int($rawStatus) || (is_string($rawStatus) && ctype_digit(trim($rawStatus)))) {
            $status = (int) $rawStatus;
            unset($result['status']);
        }
        if ($status < 400 || $status > 599) {
            $status = !empty($result['ok']) ? 200 : ((string) ($result['error'] ?? '') === 'not_found' ? 404 : 400);
        }
        http_response_code($status);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $result = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException && $e->getMessage() === 'SQL saknas') {
            http_response_code(503);
            $result = ['ok' => false, 'error' => 'SQL saknas'];
        } else {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error($flowHookAction !== '' ? $flowHookAction : 'inbox', $e::class . ': ' . $e->getMessage());
            }
            http_response_code(500);
            $result = [
                'ok' => false,
                'error' => $flowHookAction === 'inbox.reopen' ? 'reopen_failed' : 'hook_failed',
                'reason' => $e::class,
            ];
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!empty($result['background']) && function_exists('flow_inkorg_resend_after_response')) {
        flow_inkorg_resend_after_response((string) ($result['job'] ?? ''));
    }
    exit;
}

if (str_starts_with((string) ($input['action'] ?? ''), 'fortnox.')) {
    require_once __DIR__ . '/src/fortnox_lon.php';
    $flowFortnoxAction = (string) ($input['action'] ?? '');
    $flowFortnoxAttach = $flowFortnoxAction === 'fortnox.order_attach' || $flowFortnoxAction === 'fortnox.order_attach_undo';
    if ($flowFortnoxAttach) {
        require_once __DIR__ . '/src/fortnox_order_link.php';
    }
    $flowFortnoxAllowed = flow_fortnox_lon_hook_authorized($store, $flowFortnoxAction);
    if (!$flowFortnoxAllowed && $flowFortnoxAttach && function_exists('flow_fortnox_order_attach_admin_post')) {
        $flowFortnoxAllowed = flow_fortnox_order_attach_admin_post();
    }
    if (!$flowFortnoxAllowed) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    if (in_array($flowFortnoxAction, ['fortnox.pnr_check', 'fortnox.kund_hamta', 'fortnox.kund_jamfor_order', 'fortnox.kund_ratta_orgnr', 'fortnox.faktura_kopiera', 'fortnox.faktura_makulera_eller_kreditera', 'fortnox.faktura_skapa_om'], true)) {
        if ($flowFortnoxAction === 'fortnox.faktura_skapa_om') {
            $flowRedoOff = array_key_exists('dry', $input)
                && ($input['dry'] === 0 || $input['dry'] === '0' || $input['dry'] === false);
            if (!$flowRedoOff || (string) ($input['confirm'] ?? '') !== 'CONFIRM') {
                $input['dry'] = 1;
            }
        }
        require_once __DIR__ . '/src/fortnox_pnr.php';
        try {
            $result = flow_fortnox_pnr_dispatch($flowFortnoxAction, is_array($input) ? $input : []);
            $code = !empty($result['ok']) ? 200 : (int) ($result['status'] ?? 400);
            if ($code < 400 && empty($result['ok'])) {
                $code = 400;
            }
            http_response_code($code);
        } catch (InvalidArgumentException) {
            http_response_code(422);
            $result = ['ok' => false, 'error' => 'Ogiltigt anrop.'];
        } catch (Throwable) {
            http_response_code(400);
            $result = ['ok' => false, 'error' => 'Fortnox-fel.'];
        }
        unset($result['status']);
        echo flow_fortnox_pnr_json(is_array($result) ? $result : ['ok' => false, 'error' => 'Fortnox-fel.']);
        exit;
    }
    if ($flowFortnoxAction === 'fortnox.leveransdatum_satt') {
        require_once __DIR__ . '/src/fortnox_leveransdatum.php';
        try {
            $result = flow_fortnox_leveransdatum_satt(is_array($input) ? $input : []);
            http_response_code(!empty($result['ok']) ? 200 : 400);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $result = ['ok' => false, 'status' => 'fel', 'date' => '', 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            http_response_code(400);
            $msg = $e->getMessage();
            if ($msg === '' || preg_match('/bearer|access_token|refresh_token|client_secret/i', $msg)) {
                $msg = 'Fortnox-fel.';
            }
            $result = ['ok' => false, 'status' => 'fel', 'date' => '', 'error' => $msg];
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($flowFortnoxAction === 'fortnox.order_relink' || $flowFortnoxAction === 'fortnox.order_attach' || $flowFortnoxAction === 'fortnox.order_attach_undo' || $flowFortnoxAction === 'fortnox.invoice_order_lookup' || $flowFortnoxAction === 'fortnox.invoice_compare' || $flowFortnoxAction === 'fortnox.order_export' || $flowFortnoxAction === 'fortnox.orders_read') {
        require_once __DIR__ . '/src/fortnox_order_link.php';
        try {
            $result = flow_fortnox_order_link_dispatch(is_array($input) ? $input : []);
            http_response_code(!empty($result['ok']) ? 200 : 400);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $result = ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable) {
            http_response_code(400);
            $result = ['ok' => false, 'error' => 'Fortnox-fel.'];
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Okänd åtgärd.']);
    exit;
}

if (str_starts_with((string) ($input['action'] ?? ''), 'webshop.') && function_exists('flow_webshop_hook_authorized')) {
    if (!flow_webshop_hook_authorized()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    try {
        $result = flow_webshop_hook($store, $input);
        http_response_code(!empty($result['ok']) ? 200 : ((string) ($result['error'] ?? '') === 'not_found' ? 404 : 400));
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $result = ['ok' => false, 'error' => $e->getMessage()];
    } catch (RuntimeException $e) {
        // Ordrarnas SQL går inte att läsa (webshop.php flow_webshop_sql_fail). Inget skrivs.
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('webshop.hook', $e::class . ': ' . $e->getMessage());
        }
        http_response_code(503);
        $result = ['ok' => false, 'error' => 'sql_unavailable'];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (function_exists('flow_einstein_inbound_authorized') && flow_einstein_inbound_authorized()) {
    $result = flow_einstein_inbound(is_array($input) ? $input : []);
    http_response_code(!empty($result['ok']) ? 200 : 404);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (flow_ext_catalog_has('inkop') && function_exists('flow_agent_api_ordrar_inbound_authorized') && flow_agent_api_ordrar_inbound_authorized()) {
    $result = flow_agent_api_ordrar_inbound(is_array($input) ? $input : []);
    $code = 200;
    if (empty($result['ok'])) {
        $err = (string) ($result['error'] ?? '');
        $code = $err === 'not_found' ? 404 : 400;
    }
    http_response_code($code);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$token = flow_ensure_incoming_token($store);
// Den generella vägen är den enda i hook.php där kundens egen token godtas. flow_incoming_token_ok() godtar bara flows nycklar.
$flowHookCustomer = function_exists('flow_tenant_webhook_customer_auth') ? flow_tenant_webhook_customer_auth() : null;
if ($flowHookCustomer !== true && !flow_incoming_token_ok($token)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Fel token.']);
    exit;
}

try {
    $parsed = flow_parse_incoming($input);
    if ($parsed['type'] === 'reminder') {
        $row = flow_create_reminder($store, $parsed['title'], $parsed['due_at'], $parsed['note'], null, $parsed);
        echo json_encode(['ok' => true, 'type' => 'reminder', 'data' => flow_reminder_payload($row)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($parsed['type'] === 'sms' || $parsed['type'] === 'mail') {
        $row = $store->getBooking((int) $parsed['booking_id']);
        if (!$row) {
            throw new InvalidArgumentException('Bokningen finns inte.');
        }
        flow_calendar_log_append($parsed['type'], $row, $parsed['occurred_at']);
        echo json_encode(['ok' => true, 'type' => $parsed['type'], 'booking_id' => (int) $row['id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $row = flow_create_booking(
        $store,
        $parsed['customer'],
        $parsed['assignees'],
        $parsed['starts_at'],
        $parsed['ends_at'],
        $parsed['job_type'],
        $parsed
    );
    echo json_encode(['ok' => true, 'type' => 'booking', 'data' => flow_booking_payload($row)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
