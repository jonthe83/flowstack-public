<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/DbSizeRepository.php';
require_once dirname(__DIR__) . '/logg/LogRepository.php';

/**
 * Databasens storlek (Övrigt → Fel och buggar → Databas). Bara läsning, bara plattformsadmin på app.example.com (inte demon).
 * Alla andra får null; kundens egen minimala databasrad ligger i fel_status.php (flow_db_status_for med kundscope).
 *
 * @return array<string,mixed>|null tables, total_bytes, detail, log_kinds, scope, prefix, shared, shared_estimated, ok, ms, tenants
 */
function flow_db_size_report(): ?array
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return null;
    }
    try {
        require_once dirname(__DIR__) . '/platform_status/PlatformStatusDomain.php';
        if (!flow_status_scope()['platform']) {
            return null; // fliken Databas finns bara för plattformsadmin på app.example.com, inte i demon
        }
        $pdo = flow_status_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $report = flow_db_status_for(flow_status_scope(), $pdo);
    } catch (Throwable) {
        return null;
    }
    try {
        $kinds = LogRepository::on($pdo)->kindSizes(); // tenant_id = egen, för alla
    } catch (Throwable) {
        $kinds = []; // log_lines saknas
    }

    return $report + ['log_kinds' => $kinds];
}

function flow_db_size_mb(?int $bytes): string
{
    return $bytes === null ? '–' : number_format($bytes / 1048576, 2, ',', ' ');
}
