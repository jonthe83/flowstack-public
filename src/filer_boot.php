<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
/**
 * Körs före TinyFM. Nginx ignorerar auto_prepend i .htaccess, så live
 * filer.php måste själv börja med:
 * require_once __DIR__ . '/src/filer_boot.php';
 * TinyFM-filen ska inte bytas ut i övrigt vid deploy.
 *
 * IP-låset ligger bara här. index.php och kampanjgrinden i övrigt rörs inte.
 * Listan är data/.private/tinyfm_allowlist.txt (en CIDR per rad). Saknas den
 * blir det 403 innan kampanjrutan. Lägg till en IP genom att redigera filen
 * på servern — ingen ny koddeploy.
 */
require_once __DIR__ . '/tinyfm_allow.php';

if (PHP_SAPI !== 'cli') {
    flow_tinyfm_guard();
    $GLOBALS['_FLOW_TINYFM_PASSED'] = true;
}

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/layout.php';

flow_gate();

// flow_gate() sköt upp kakförnyelsen till efter butiken (epoch). Slutför den här,
// bara när en förnyelse väntar, så att filer.php inte öppnar butiken i onödan.
if (!empty($GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE'])) {
    try {
        flow_boot_store();
        if (!flow_auth_recheck_or_login()) {
            flow_render_login(null, 0);
            exit;
        }
    } catch (Throwable $e) {
        $busy = $e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e));
        http_response_code($busy ? 503 : 500);
        header('Content-Type: text/html; charset=utf-8');
        $public = function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.';
        echo '<!doctype html><meta charset="utf-8"><title>FLOW</title><p>' . htmlspecialchars($public, ENT_QUOTES, 'UTF-8') . '</p>';
        exit;
    }
}
