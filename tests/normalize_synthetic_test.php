<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Tests core normalization helpers with 100% synthetic data.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/normalize.php';

function assert_eq(mixed $actual, mixed $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
}

if (function_exists('flow_norm_email')) {
    assert_eq(flow_norm_email('  Anna.Exempel@Example.COM  '), 'anna.exempel@example.com', 'flow_norm_email');
}
if (function_exists('flow_norm_phone')) {
    $p = flow_norm_phone('+46 70 174 06 05');
    if (!is_string($p) || $p === '') {
        fwrite(STDERR, "flow_norm_phone returned empty\n");
        exit(1);
    }
}
if (function_exists('flow_fold')) {
    assert_eq(flow_fold('Åsa Öberg'), 'asa oberg', 'flow_fold');
}
