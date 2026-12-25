<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source outbound guard (respects send_guard_kill switch without hosted multi-tenant queue).

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

if (!function_exists('flow_send_guard_pdo')) {
    function flow_send_guard_pdo(): ?PDO
    {
        if (function_exists('flow_data_pdo')) {
            try {
                $pdo = flow_data_pdo();
                return $pdo instanceof PDO ? $pdo : null;
            } catch (Throwable) {
                return null;
            }
        }
        return null;
    }
}

if (!function_exists('flow_send_guard_ensure_tables')) {
    function flow_send_guard_ensure_tables(PDO $pdo, string $driver = 'sqlite'): void
    {
        if ($driver === 'mysql') {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS send_guard_kill (
                    id TINYINT PRIMARY KEY,
                    killed TINYINT NOT NULL DEFAULT 0,
                    reason VARCHAR(255) NOT NULL DEFAULT "",
                    updated_at DATETIME NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            return;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS send_guard_kill (
                id INTEGER PRIMARY KEY,
                killed INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL DEFAULT "",
                updated_at TEXT NULL
            )'
        );
    }
}

if (!function_exists('flow_send_guard_kill_set')) {
    function flow_send_guard_kill_set(bool $killed, string $reason = '', ?PDO $pdo = null): bool
    {
        $pdo = $pdo ?? flow_send_guard_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            flow_send_guard_ensure_tables($pdo, $driver);
            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare('REPLACE INTO send_guard_kill (id, killed, reason, updated_at) VALUES (1, ?, ?, ?)');
            $stmt->execute([$killed ? 1 : 0, $reason, $now]);
            return true;
        } catch (Throwable) {
            return false;
        }
    }
}

if (!function_exists('flow_send_guard_kill_state')) {
    /** @return array{killed:int, reason:string, updated_at:?string} */
    function flow_send_guard_kill_state(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? flow_send_guard_pdo();
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->query('SELECT killed, reason, updated_at FROM send_guard_kill WHERE id = 1 LIMIT 1');
                $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
                if (is_array($row)) {
                    return [
                        'killed' => (int) ($row['killed'] ?? 0),
                        'reason' => (string) ($row['reason'] ?? ''),
                        'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
                    ];
                }
            } catch (Throwable) {
                // Table not yet created: default open state.
            }
        }
        return ['killed' => 0, 'reason' => '', 'updated_at' => null];
    }
}

if (!function_exists('send_guard_check')) {
    /**
     * Outbound send guard check called by mail, quote, and SMS senders.
     *
     * @return array{send:bool, ok:bool, allowed:bool, queued:bool, reason:string}
     */
    function send_guard_check(mixed ...$args): array
    {
        unset($args);
        $ks = flow_send_guard_kill_state();
        if (!empty($ks['killed'])) {
            $why = $ks['reason'] !== '' ? 'kill_switch: ' . $ks['reason'] : 'kill_switch';
            return ['send' => false, 'ok' => false, 'allowed' => false, 'queued' => false, 'reason' => $why];
        }
        return ['send' => true, 'ok' => true, 'allowed' => true, 'queued' => false, 'reason' => 'oss_single_tenant'];
    }
}

if (!function_exists('flow_send_guard_check')) {
    function flow_send_guard_check(mixed ...$args): array
    {
        return send_guard_check(...$args);
    }
}

if (!function_exists('flow_send_guard_gate')) {
    /**
     * @param string|array<string, mixed> $channel
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    function flow_send_guard_gate(string|array $channel = '', string $recipient = '', string $body = '', array $context = []): array
    {
        $decision = send_guard_check($channel, $recipient, $body, $context);
        if (empty($decision['send'])) {
            return [
                'action' => 'stop',
                'inner' => false,
                'manual_pending' => false,
                'ticket' => '',
                'ok' => false,
                'allowed' => false,
                'reason' => $decision['reason'],
                'claim_id' => null,
                'result' => ['ok' => false, 'error' => 'Utskick är stoppade (' . $decision['reason'] . ').'],
            ];
        }
        return [
            'action' => 'send',
            'inner' => true,
            'manual_pending' => false,
            'ticket' => '',
            'ok' => true,
            'allowed' => true,
            'reason' => 'oss_single_tenant',
            'claim_id' => null,
        ];
    }
}

if (!function_exists('flow_send_guard_mark')) {
    /**
     * @param array<string, mixed> $gate
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    function flow_send_guard_mark(array $gate = [], array $result = []): array
    {
        unset($gate);
        return $result;
    }
}

if (!function_exists('flow_send_guard_release')) {
    function flow_send_guard_release(array $gate = []): void
    {
        unset($gate);
    }
}

if (!function_exists('flow_send_guard_settle')) {
    function flow_send_guard_settle(array $gate = []): void
    {
        unset($gate);
    }
}

if (!function_exists('flow_send_guard_queue_blocked')) {
    function flow_send_guard_queue_blocked(mixed ...$args): array
    {
        unset($args);
        return ['ok' => false, 'queued' => false, 'reason' => 'oss_stub'];
    }
}

if (!function_exists('flow_send_guard_purge_sent_jobs')) {
    function flow_send_guard_purge_sent_jobs(PDO $pdo, int $days, ?int $now = null, ?callable $timeUp = null): int
    {
        unset($pdo, $days, $now, $timeUp);
        return 0;
    }
}

if (!function_exists('flow_send_guard_tick_drain_enabled')) {
    function flow_send_guard_tick_drain_enabled(): bool
    {
        return false;
    }
}

if (!function_exists('flow_send_guard_state')) {
    /**
     * Emergency stop state, same shape as the hosted send_guard_state row.
     * The single-tenant kill switch is stored in send_guard_kill and mirrored here
     * so the fast SELECT on send_guard_state sees the same killed flag.
     *
     * @return array{killed:int,killed_at:string,last_run:string,alarm_at:string}
     */
    function flow_send_guard_state(PDO $pdo): array
    {
        $ks = flow_send_guard_kill_state($pdo);
        $killed = !empty($ks['killed']) ? 1 : 0;
        $killedAt = $killed === 1 ? (string) ($ks['updated_at'] ?? '') : '';
        $fallback = ['killed' => $killed, 'killed_at' => $killedAt, 'last_run' => '', 'alarm_at' => ''];
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS send_guard_state (
                        id INT NOT NULL,
                        tenant_id INT NOT NULL,
                        killed TINYINT NOT NULL DEFAULT 0,
                        killed_at DATETIME NULL,
                        last_run DATETIME NULL,
                        alarm_at DATETIME NULL,
                        PRIMARY KEY (id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS send_guard_state (
                        id INTEGER NOT NULL,
                        tenant_id INTEGER NOT NULL,
                        killed INTEGER NOT NULL DEFAULT 0,
                        killed_at TEXT NULL,
                        last_run TEXT NULL,
                        alarm_at TEXT NULL,
                        PRIMARY KEY (id)
                    )'
                );
            }
            $tenant = function_exists('flow_tenant_param') ? (int) flow_tenant_param() : 1;
            if ($tenant < 1) {
                $tenant = 1;
            }
            $stmt = $pdo->prepare('SELECT killed, killed_at, last_run, alarm_at FROM send_guard_state WHERE tenant_id = ? ORDER BY id ASC LIMIT 1');
            $row = false;
            if ($stmt instanceof PDOStatement && $stmt->execute([$tenant])) {
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!is_array($row)) {
                $ins = $pdo->prepare('INSERT INTO send_guard_state (id, tenant_id, killed, killed_at) VALUES (?, ?, ?, ?)');
                $ins->execute([$tenant, $tenant, $killed, $killedAt !== '' ? $killedAt : null]);
                return $fallback;
            }
            if ((int) ($row['killed'] ?? 0) !== $killed) {
                $upd = $pdo->prepare('UPDATE send_guard_state SET killed = ?, killed_at = ? WHERE tenant_id = ?');
                $upd->execute([$killed, $killedAt !== '' ? $killedAt : null, $tenant]);
            }
            return [
                'killed' => $killed,
                'killed_at' => $killed === 1 ? ($killedAt !== '' ? $killedAt : (string) ($row['killed_at'] ?? '')) : '',
                'last_run' => (string) ($row['last_run'] ?? ''),
                'alarm_at' => (string) ($row['alarm_at'] ?? ''),
            ];
        } catch (Throwable) {
            return $fallback;
        }
    }
}
