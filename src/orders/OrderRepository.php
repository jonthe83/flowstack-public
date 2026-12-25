<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source order/purchase repository (neutral SQL implementation for tenant 1).

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

if (!class_exists('FlowOrderRepository')) {
    final class FlowOrderRepository
    {
        public const LIVE = ' AND deleted_at IS NULL';
        public const LIVE_P = ' AND p.deleted_at IS NULL';

        /** @return array{0:string, 1:string} */
        public function migratePurchasesDdl(): array
        {
            $mysql = 'CREATE TABLE IF NOT EXISTS purchases (
                reminder_id INT NOT NULL,
                tenant_id INT NOT NULL DEFAULT 1,
                payload LONGTEXT NOT NULL,
                updated_at DATETIME NOT NULL,
                company VARCHAR(64) NOT NULL DEFAULT "",
                kind VARCHAR(64) NOT NULL DEFAULT "",
                seller VARCHAR(128) NOT NULL DEFAULT "",
                klart TINYINT NOT NULL DEFAULT 0,
                created_at DATETIME NULL,
                deleted_at DATETIME NULL,
                PRIMARY KEY (tenant_id, reminder_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

            $sqlite = 'CREATE TABLE IF NOT EXISTS purchases (
                reminder_id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL DEFAULT 1,
                payload TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                company TEXT NOT NULL DEFAULT "",
                kind TEXT NOT NULL DEFAULT "",
                seller TEXT NOT NULL DEFAULT "",
                klart INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NULL,
                deleted_at TEXT NULL,
                PRIMARY KEY (tenant_id, reminder_id)
            )';

            return [$mysql, $sqlite];
        }

        public function createPurchasesDocumentTable(PDO $pdo, string $driver): void
        {
            [$mysql, $sqlite] = $this->migratePurchasesDdl();
            $pdo->exec($driver === 'mysql' ? $mysql : $sqlite);
        }

        public function ensureOrderDeleteAudit(PDO $pdo, string $driver): void
        {
            if ($driver === 'mysql') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS order_delete_audit (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL DEFAULT 1,
                        reminder_id INT NOT NULL,
                        actor VARCHAR(128) NOT NULL DEFAULT "",
                        reason TEXT NULL,
                        created_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                return;
            }
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS order_delete_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tenant_id INTEGER NOT NULL DEFAULT 1,
                    reminder_id INTEGER NOT NULL,
                    actor TEXT NOT NULL DEFAULT "",
                    reason TEXT NULL,
                    created_at TEXT NOT NULL
                )'
            );
        }

        public function ensureOrderOwnerAudit(PDO $pdo, string $driver): void
        {
            if ($driver === 'mysql') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS order_owner_audit (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL DEFAULT 1,
                        reminder_id INT NOT NULL,
                        old_owner VARCHAR(128) NOT NULL DEFAULT "",
                        new_owner VARCHAR(128) NOT NULL DEFAULT "",
                        actor VARCHAR(128) NOT NULL DEFAULT "",
                        created_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                return;
            }
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS order_owner_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tenant_id INTEGER NOT NULL DEFAULT 1,
                    reminder_id INTEGER NOT NULL,
                    old_owner TEXT NOT NULL DEFAULT "",
                    new_owner TEXT NOT NULL DEFAULT "",
                    actor TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL
                )'
            );
        }

        public function ensureOrderMobilAudit(PDO $pdo, string $driver): void
        {
            if ($driver === 'mysql') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS order_mobil_audit (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL DEFAULT 1,
                        reminder_id INT NOT NULL,
                        payload TEXT NULL,
                        created_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                return;
            }
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS order_mobil_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tenant_id INTEGER NOT NULL DEFAULT 1,
                    reminder_id INTEGER NOT NULL,
                    payload TEXT NULL,
                    created_at TEXT NOT NULL
                )'
            );
        }

        public function ensureFortnoxOrderAudit(PDO $pdo, string $driver): void
        {
            if ($driver === 'mysql') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS fortnox_order_audit (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL DEFAULT 1,
                        reminder_id INT NOT NULL,
                        document_number VARCHAR(64) NOT NULL DEFAULT "",
                        status VARCHAR(64) NOT NULL DEFAULT "",
                        created_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                return;
            }
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS fortnox_order_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tenant_id INTEGER NOT NULL DEFAULT 1,
                    reminder_id INTEGER NOT NULL,
                    document_number TEXT NOT NULL DEFAULT "",
                    status TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL
                )'
            );
        }

        public function liveSql(PDO $pdo): string
        {
            unset($pdo);
            return self::LIVE;
        }

        public function sqliteBusyTimeout(PDO $pdo): void
        {
            try {
                if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    $pdo->exec('PRAGMA busy_timeout = 5000');
                }
            } catch (Throwable) {
            }
        }

        /** @return array<string, array<string, mixed>> */
        public function loadAll(PDO $pdo): array
        {
            try {
                $stmt = $pdo->prepare('SELECT reminder_id, payload FROM purchases WHERE tenant_id = 1 AND deleted_at IS NULL');
                $stmt->execute();
                $out = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $decoded = json_decode((string) ($row['payload'] ?? ''), true);
                    if (is_array($decoded)) {
                        $decoded['reminder_id'] = (int) ($row['reminder_id'] ?? 0);
                        $out[(string) $decoded['reminder_id']] = $decoded;
                    }
                }
                return $out;
            } catch (Throwable) {
                return [];
            }
        }

        /** @return array<string, mixed>|null */
        public function get(PDO $pdo, int $reminderId): ?array
        {
            try {
                $stmt = $pdo->prepare('SELECT payload FROM purchases WHERE tenant_id = 1 AND reminder_id = ? AND deleted_at IS NULL LIMIT 1');
                $stmt->execute([$reminderId]);
                $raw = $stmt->fetchColumn();
                if (!is_string($raw) || $raw === '') {
                    return null;
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    return null;
                }
                $decoded['reminder_id'] = $reminderId;
                return $decoded;
            } catch (Throwable) {
                return null;
            }
        }

        /** @return array<int, array<string, mixed>> */
        public function listFromPayload(PDO $pdo, string $company = '', bool $klart = false, ?int $limit = null, int $offset = 0, ?string $kind = null): array
        {
            unset($company, $klart, $kind);
            $all = array_values($this->loadAll($pdo));
            if ($offset > 0 || $limit !== null) {
                return array_slice($all, $offset, $limit);
            }
            return $all;
        }

        /** @return array<int, array<string, mixed>> */
        public function listRows(PDO $pdo, string $company = '', bool $klart = false, ?int $limit = null, int $offset = 0, ?string $kind = null): array
        {
            return $this->listFromPayload($pdo, $company, $klart, $limit, $offset, $kind);
        }

        public function listCount(PDO $pdo, string $company = '', bool $klart = false): int
        {
            unset($company, $klart);
            return $this->countAll($pdo);
        }

        public function hasListSkip(PDO $pdo, string $company = '', bool $klart = false): bool
        {
            unset($pdo, $company, $klart);
            return false;
        }

        public function countAll(PDO $pdo): int
        {
            try {
                return (int) $pdo->query('SELECT COUNT(*) FROM purchases WHERE tenant_id = 1 AND deleted_at IS NULL')->fetchColumn();
            } catch (Throwable) {
                return 0;
            }
        }

        public function countForContact(PDO $pdo, int $contactId): int
        {
            unset($pdo, $contactId);
            return 0;
        }

        /** @param int[] $contactIds @return array<int, int> */
        public function countsForContacts(PDO $pdo, array $contactIds, string $extra = ''): array
        {
            unset($pdo, $extra);
            $out = [];
            foreach ($contactIds as $id) {
                $out[(int) $id] = 0;
            }
            return $out;
        }

        public function contactIdFor(PDO $pdo, int $orderId): ?int
        {
            $row = $this->get($pdo, $orderId);
            $cid = (int) ($row['contact_id'] ?? 0);
            return $cid > 0 ? $cid : null;
        }

        /** @return array<int, array<string, mixed>> */
        public function ordersForContact(PDO $pdo, int $contactId): array
        {
            unset($pdo, $contactId);
            return [];
        }

        public function viewCacheStamp(PDO $pdo): string
        {
            try {
                $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(MAX(updated_at), "") AS m FROM purchases WHERE tenant_id = 1')->fetch(PDO::FETCH_ASSOC);
                return is_array($row) ? ((int) ($row['c'] ?? 0) . ':' . (string) ($row['m'] ?? '')) : '0:';
            } catch (Throwable) {
                return '0:';
            }
        }

        /** @return string[] */
        public function columnNames(PDO $pdo): array
        {
            return ['reminder_id', 'tenant_id', 'payload', 'updated_at', 'company', 'kind', 'seller', 'klart', 'created_at', 'deleted_at'];
        }

        /** @return string[] */
        public function probeColumnNames(PDO $pdo): array
        {
            return $this->columnNames($pdo);
        }

        /** @return array<string, mixed>|null */
        public function lockRow(PDO $pdo, int $id): ?array
        {
            return $this->get($pdo, $id);
        }

        /** @param array<string, mixed> $row */
        public function storeRow(PDO $pdo, array $row, bool $exists = false): void
        {
            $id = (int) ($row['reminder_id'] ?? 0);
            if ($id <= 0) {
                return;
            }
            $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $now = gmdate('Y-m-d H:i:s');
            if ($exists) {
                $stmt = $pdo->prepare('UPDATE purchases SET payload = ?, updated_at = ?, company = ?, kind = ?, seller = ?, klart = ?, deleted_at = NULL WHERE tenant_id = 1 AND reminder_id = ?');
                $stmt->execute([$json, $now, (string) ($row['company'] ?? ''), (string) ($row['kind'] ?? ''), (string) ($row['seller'] ?? ''), !empty($row['klart']) ? 1 : 0, $id]);
            } else {
                $stmt = $pdo->prepare('REPLACE INTO purchases (reminder_id, tenant_id, payload, updated_at, company, kind, seller, klart, created_at, deleted_at) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, NULL)');
                $stmt->execute([$id, $json, $now, (string) ($row['company'] ?? ''), (string) ($row['kind'] ?? ''), (string) ($row['seller'] ?? ''), !empty($row['klart']) ? 1 : 0, $now]);
            }
        }

        /** @return array<string, mixed>|null */
        public function patch(PDO $pdo, int $reminderId, callable $mutator): ?array
        {
            $cur = $this->get($pdo, $reminderId);
            if ($cur === null) {
                return null;
            }
            $next = $mutator($cur);
            if (!is_array($next)) {
                return $cur;
            }
            $next['reminder_id'] = $reminderId;
            $this->storeRow($pdo, $next, true);
            return $next;
        }

        public function deleteRow(PDO $pdo, int $reminderId): void
        {
            try {
                $stmt = $pdo->prepare('UPDATE purchases SET deleted_at = ? WHERE tenant_id = 1 AND reminder_id = ?');
                $stmt->execute([gmdate('Y-m-d H:i:s'), $reminderId]);
            } catch (Throwable) {
            }
        }

        /**
         * Safe fallback for optional legacy query helpers in single-tenant OSS mode.
         *
         * @param array<int, mixed> $args
         * @return array<int, mixed>
         */
        public function __call(string $name, array $args): array
        {
            unset($name, $args);
            return [];
        }
    }
}

if (!function_exists('flow_order_repository')) {
    function flow_order_repository(): FlowOrderRepository
    {
        static $repo = null;
        if (!$repo instanceof FlowOrderRepository) {
            $repo = new FlowOrderRepository();
        }
        return $repo;
    }
}
