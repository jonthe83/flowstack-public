<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source InkopRepository schema & stub.

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

if (!class_exists('InkopRepository')) {
    final class InkopRepository
    {
        public static function mysqlSchemaSql(): string
        {
            return 'CREATE TABLE IF NOT EXISTS inkop_mallar (
                mall_id VARCHAR(128) NOT NULL,
                tenant_id INT NOT NULL DEFAULT 1,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (tenant_id, mall_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }

        public static function sqliteSchemaSql(): string
        {
            return 'CREATE TABLE IF NOT EXISTS inkop_mallar (
                mall_id TEXT NOT NULL,
                tenant_id INTEGER NOT NULL DEFAULT 1,
                payload TEXT NOT NULL,
                PRIMARY KEY (tenant_id, mall_id)
            )';
        }

        /** @param array<int, mixed> $args @return array<int, mixed> */
        public function __call(string $name, array $args): array
        {
            unset($name, $args);
            return [];
        }
    }
}
