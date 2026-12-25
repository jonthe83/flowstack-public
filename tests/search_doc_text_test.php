<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies that search normalization and the renamed flow_search_doc_like do not collide.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/search/flow_search_norm.php';
require_once $root . '/src/search/SearchDocText.php';

if (!function_exists('flow_search_like') || !function_exists('flow_search_doc_like')) {
    fwrite(STDERR, "Missing search_like functions\n");
    exit(1);
}
$a = flow_search_like('Exempel');
$b = flow_search_doc_like('Exempel');
if (!is_string($a) || !is_string($b) || $a === '' || $b === '') {
    fwrite(STDERR, "Search like functions returned empty\n");
    exit(1);
}
