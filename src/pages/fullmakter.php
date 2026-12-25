<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
if (!function_exists('flow_esign_page_html')) {
    require_once dirname(__DIR__) . '/esign.php';
}
return flow_esign_page_html();
