<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('app');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Redirect-URI för Flowstacks delade Entra-app «Flowstack Mejl» (https://app.example.com/m365-callback.php). Bara GET.
 * Kräver inloggad admin (sessionen); annars går besökaren till inloggningen. Ett svar utan giltigt state gör ingenting.
 * Allt i src/mail_accounts/M365Consent.php. Vilande utan data/.private/secrets/m365-app.json.
 */

require __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/mail_accounts/M365Consent.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    flow_redirect(flow_url('index.php'));
}
flow_m365_consent_callback_entry($_GET);
