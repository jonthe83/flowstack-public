<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Sidan är vy. Den här raden är behörighetsläget innan HTML ritas.
 * Utloggad personal ser samma sida som tidigare, utan lagerläget.
 */
function flow_inbox_page_boot(): void
{
    $GLOBALS['_FLOW_INBOX_PAGE_AUTH'] = function_exists('flow_auth_ok') && flow_auth_ok();
}
