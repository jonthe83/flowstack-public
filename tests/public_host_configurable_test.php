<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies that public_host allowlist reads ONLY configured hosts and has no hardcoded private domains.

$root = dirname(__DIR__);
if (!function_exists('flow_config')) {
    function flow_config(): array
    {
        return [
            'public_base' => 'https://app.example.com',
            'public_hosts' => ['app.example.com', 'portal.example.com'],
        ];
    }
}

require_once $root . '/src/public_host.php';

$list = flow_public_allowlist();
if (count($list) !== 2) {
    fwrite(STDERR, 'Expected exactly 2 configured hosts, got ' . count($list) . "\n");
    exit(1);
}
if (!isset($list['app.example.com']) || $list['app.example.com'] !== 'https://app.example.com') {
    fwrite(STDERR, "Expected app.example.com in allowlist\n");
    exit(1);
}
if (!isset($list['portal.example.com'])) {
    fwrite(STDERR, "Expected portal.example.com in allowlist\n");
    exit(1);
}
