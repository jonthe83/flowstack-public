<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Front-controller för OAuth 2.1 mot /api/mcp (Fas 2). .htaccess skickar hit /.well-known/oauth-protected-resource[/api/mcp],
 * /.well-known/oauth-authorization-server och /api/oauth/*. Routern och logiken ligger i src/api/oauth_router.php.
 *
 * Discovery, register, token och revoke är stateless: ingen session och ingen cookie. Bara /api/oauth/authorize använder den vanliga
 * Flowstack-sessionen (inloggning och CSRF), så sessionen startas bara för den rutten.
 */

$flowOauthPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
$flowOauthSession = preg_match('#/api/oauth/authorize/?\z#', $flowOauthPath) === 1;
if (!$flowOauthSession) {
    $GLOBALS['FLOW_NO_SESSION'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
}
require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/api/oauth_router.php';

if (!$flowOauthSession) {
    unset($_COOKIE[function_exists('flow_auth_cookie_name') ? flow_auth_cookie_name() : 'flow_auth']); // stateless: ingen kaka läses
}
try {
    flow_boot(); // butik och kund (värdnamnet); okänd värd svarar 404 av tenant-lagret
} catch (Throwable $e) {
    error_log('oauth: boot misslyckades: ' . get_class($e));
    flow_oauth_emit(flow_oauth_json(flow_oauth_error(500, 'server_error', 'Tjänsten är tillfälligt otillgänglig.')), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}
flow_oauth_run();
exit;
