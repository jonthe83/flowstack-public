<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies core security helper module loads cleanly and HTML escaping works.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/security.php';

if (function_exists('e')) {
    $escaped = e('<script>alert("x")</script>');
    if (str_contains($escaped, '<script>')) {
        fwrite(STDERR, "HTML escaping helper e() did not escape script tag\n");
        exit(1);
    }
}
