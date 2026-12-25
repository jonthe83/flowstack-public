<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/mail_queue/MailQueueRepository.php';
require_once __DIR__ . '/bookings/repository.php';
require_once __DIR__ . '/calendar/CalendarRepository.php';

/**
 * Läsmätning för Outlook-kalendern (CLA-35). Bara SELECT: inga skrivningar, inga raderingar, inget nät.
 * Delas av CLI-verktyget (tools/matning_kalender_tick.php) och sidan Super Flow Admin → Mätning (kunder/flowstack/MatningPage.php).
 * Frågorna körs per kund med `tenant_id = ?`, så spärren (src/db/tenant_guard.php) inte stoppar dem.
 */

/**
 * @return list<array{tenant: int, tlog_tdet: int, outlook: int, outlook_slutade: int}>
 */
function matning_kalender_rapport(PDO $pdo, string $idag): array
{
    try {
        $ids = $pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException) {
        $ids = [1]; // tenants saknas före tenant-migreringen: en kund
    }
    $mq = new FlowMailQueueRepository($pdo);
    $bok = new FlowBookingRepository($pdo);
    $cal = CalendarRepository::on($pdo);
    $rader = [];
    foreach ($ids as $id) {
        $tenant = (int) $id;
        $outlook = $cal->outlookMatningCounts($tenant, $bok->idsEndedBefore($tenant, $idag));
        $rader[] = [
            'tenant' => $tenant,
            'tlog_tdet' => $mq->tlogTdetCount($tenant),
            'outlook' => $outlook['outlook'],
            'outlook_slutade' => $outlook['outlook_slutade'],
        ];
    }

    return $rader;
}
