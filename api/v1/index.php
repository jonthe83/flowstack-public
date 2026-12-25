<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Front-controller för Flowstack REST-API /api/v1 (och /api/mcp). .htaccess skickar hit alla /api/v1/* och /api/mcp.
 * Personlig Bearer-nyckel, ingen session och ingen cookie. Routern och svarskuvertet ligger i src/api/api_router.php.
 */

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/api/api_router.php';

unset($_COOKIE[function_exists('flow_auth_cookie_name') ? flow_auth_cookie_name() : 'flow_auth']); // API:t känner bara Bearer-nyckeln
try {
    flow_boot(); // butik och kund (värdnamnet); okänd värd svarar 404 av tenant-lagret
} catch (Throwable $e) {
    error_log('api: boot misslyckades: ' . get_class($e));
    flow_api_emit(flow_api_error(500, 'server_error', 'Tjänsten är tillfälligt otillgänglig.'), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}
flow_api_run();
exit;
