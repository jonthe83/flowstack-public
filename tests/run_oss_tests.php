<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Runner for the synthetic single-tenant open-source test suite.

$root = dirname(__DIR__);
$tests = glob(__DIR__ . '/*_test.php') ?: [];
sort($tests);

if ($tests === []) {
    fwrite(STDERR, "No test files found in " . __DIR__ . "\n");
    exit(1);
}

$passed = 0;
$failed = 0;

foreach ($tests as $file) {
    $name = basename($file);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    if ($code === 0) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name} (exit {$code})\n";
        foreach ($out as $line) {
            echo "       {$line}\n";
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed (" . count($tests) . " total)\n";
exit($failed > 0 ? 1 : 0);
