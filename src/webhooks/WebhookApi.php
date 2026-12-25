<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Zapier-sidan. Behörigheten sitter kvar i anroparen.
 * Ritar samma HTML. Ingen SQL och inget utskick.
 */
function flow_webhook_page_render(FlowStore $store, ?string $flash): string
{
    if (!function_exists('flow_flash_html')) {
        require_once dirname(__DIR__) . '/layout.php';
    }
    if (function_exists('flow_flash_text')) {
        $flash = flow_flash_text($flash);
    }
    $outgoing = flow_outgoing_url($store);
    $token = flow_mask_incoming_token(flow_incoming_token_current($store));
    $hookUrl = function_exists('flow_public_url') ? flow_public_url('hook.php') : flow_url('hook.php');

    return require dirname(__DIR__) . '/pages/zapier.php';
}
