<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

if (PHP_SAPI !== 'cli') { /* flow-deny-direct */
    $flowScript = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $flowSelf = realpath(__FILE__);
    if ($flowScript !== false && $flowSelf !== false && $flowScript === $flowSelf) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        exit;
    }
}

// Add instance-specific reply guidelines here if desired.
return '';