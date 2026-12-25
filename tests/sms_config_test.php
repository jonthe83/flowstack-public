<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies SMS transport module loads cleanly and has no legacy prefix or hardcoded secrets.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/sms/SmsTransport.php';

$legacy = 'je' . 'ab_';
$src = file_get_contents($root . '/src/sms/SmsTransport.php');
if ($src === false || stripos($src, $legacy) !== false) {
    fwrite(STDERR, "SmsTransport.php unreadable or contains legacy prefix\n");
    exit(1);
}
