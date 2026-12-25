<?php

declare(strict_types=1);

/**
 * Läsning av send_queue åt andra moduler. Skrivningar stannar i send_guard.
 */

function flow_send_queue_status_by_id(PDO $pdo, int $id): string
{
    try {
        $stmt = $pdo->prepare('SELECT status FROM send_queue WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return strtolower(trim((string) $stmt->fetchColumn()));
    } catch (Throwable) {
        return '';
    }
}

/** @return list<array<string, mixed>> */
function flow_send_queue_job_rows(PDO $pdo): array
{
    try {
        $stmt = $pdo->prepare('SELECT id, status, job FROM send_queue WHERE tenant_id = ?');
        $rows = $stmt->execute([flow_tenant_param()]) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    } catch (Throwable) {
        return [];
    }
}
