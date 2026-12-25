<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Smoke test: initializes a fresh SQLite database using the exported schema/sqlite.php
// and verifies core tables exist and accept synthetic tenant 1 records.

$root = dirname(__DIR__);
if (!defined('FLOW_ROOT')) {
    define('FLOW_ROOT', $root);
}

$tmpDir = sys_get_temp_dir() . '/flowstack-oss-test-' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0750, true);
$dbPath = $tmpDir . '/app.sqlite';

register_shutdown_function(static function () use ($tmpDir): void {
    @unlink($tmpDir . '/app.sqlite');
    @rmdir($tmpDir);
});

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sql = require $root . '/schema/sqlite.php';
if (!is_string($sql) || trim($sql) === '') {
    fwrite(STDERR, "schema/sqlite.php did not return SQL string\n");
    exit(1);
}

$pdo->exec($sql);

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
$expected = ['customers', 'bookings', 'reminders', 'reminder_lists', 'settings', 'notes_t'];
foreach ($expected as $tbl) {
    if (!in_array($tbl, $tables, true)) {
        fwrite(STDERR, "Missing core table after schema init: {$tbl}\n");
        exit(1);
    }
}

$now = gmdate('Y-m-d H:i:s');
$stmt = $pdo->prepare("INSERT INTO customers (tenant_id, name, created_at) VALUES (?, ?, ?)");
$stmt->execute([1, 'Anna Exempel', $now]);
$cid = (int) $pdo->lastInsertId();

$row = $pdo->query("SELECT id, name, tenant_id FROM customers WHERE id = {$cid}")->fetch(PDO::FETCH_ASSOC);
if (!$row || $row['name'] !== 'Anna Exempel' || (int) $row['tenant_id'] !== 1) {
    fwrite(STDERR, "Synthetic customer insert/read failed\n");
    exit(1);
}

$stmt2 = $pdo->prepare("INSERT INTO reminder_lists (tenant_id, name, created_at) VALUES (?, ?, ?)");
$stmt2->execute([1, 'Att göra', $now]);
$listCount = (int) $pdo->query("SELECT COUNT(*) FROM reminder_lists WHERE tenant_id = 1")->fetchColumn();
if ($listCount !== 1) {
    fwrite(STDERR, "Synthetic reminder_list insert failed\n");
    exit(1);
}
