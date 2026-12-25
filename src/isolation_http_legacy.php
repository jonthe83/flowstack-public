<?php
declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

// Bara PHP < 8.4. PHP 8.5 varnar redan vid kompilering när $http_response_header nämns.

/** @return array{0:string|false,1:?array} */
function flow_isolation_fgc_legacy(string $url, bool $useIncludePath, $context): array
{
    $raw = @file_get_contents($url, $useIncludePath, $context);

    return [$raw, isset($http_response_header) && is_array($http_response_header) ? $http_response_header : null];
}
