<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies install.php requirements and InstallDomain load cleanly in single-tenant mode.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/install/InstallDomain.php';

$installSrc = file_get_contents($root . '/install.php');
if ($installSrc === false || !str_contains($installSrc, 'AGPL-3.0-or-later')) {
    fwrite(STDERR, "install.php missing AGPL-3.0-or-later license header\n");
    exit(1);
}
