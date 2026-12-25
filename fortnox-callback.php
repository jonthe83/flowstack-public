<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('app');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Redirect-URI för Flowstacks Fortnox-app (https://app.example.com/fortnox-callback.php) och appens landningssida
 * från Fortnox appmarknad. Bara GET. Kräver inloggad admin (sessionen); annars går besökaren till inloggningen.
 * Ett svar utan giltigt state växlar aldrig en kod. Allt i src/fortnox_app_oauth.php.
 */

require __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/fortnox_app_oauth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    flow_redirect(flow_url('index.php'));
}
flow_fortnox_app_callback_entry($_GET);
