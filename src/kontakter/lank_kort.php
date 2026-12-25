<?php

declare(strict_types=1);

/**
 * Kontaktens kopplingar på kortet.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kopplade påminnelser, ordrar och bokningar. Högst FLOW_KONTAKT_LINK_CAP rader
 * läses. counts är hela träffen. partial när tidsbudgeten eller en fråga tar slut.
 *
 * @return array{reminders:list<array<string,mixed>>,orders:list<array<string,mixed>>,bookings:list<array<string,mixed>>,counts:array{reminders:int,orders:int,bookings:int},partial:bool}
 */
function flow_kontakt_links(FlowStore $store, string $id): array
{
    $cap = FLOW_KONTAKT_LINK_CAP;
    $out = [
        'reminders' => [],
        'orders' => [],
        'bookings' => [],
        'counts' => ['reminders' => 0, 'orders' => 0, 'bookings' => 0],
        'partial' => false,
    ];
    if ($id === '') {
        return $out;
    }
    $stop = static function () use (&$out): bool {
        if (!flow_kontakt_card_budget_hit()) {
            return false;
        }
        $out['partial'] = true;

        return true;
    };
    if ($store instanceof FlowPdoStore) {
        if ($stop()) {
            return $out;
        }
        try {
            $n = ReminderRepository::prepare($store->pdo(), 'r5d499f1ff2');
            $n->execute([flow_tenant_param(), $id]);
            $out['counts']['reminders'] = (int) $n->fetchColumn();
            $stmt = $store->pdo()->prepare(
                'SELECT ' . flow_reminder_list_columns(true, $store->pdo()) . flow_reminder_sql('rd6b8207e9b') . $cap
            );
            $stmt->execute([flow_tenant_param(), $id]);
            foreach ($stmt->fetchAll() as $row) {
                if (is_array($row)) {
                    $out['reminders'][] = flow_hydrate_reminder($row);
                }
            }
        } catch (Throwable) {
            $out['partial'] = true;
        }
        if (!$stop()) {
            try {
                $out['counts']['bookings'] = flow_booking_repository($store->pdo())->countForContact($id);
                foreach (flow_booking_repository($store->pdo())->detailedForContact($id, $cap) as $row) {
                    if (is_array($row)) {
                        $out['bookings'][] = flow_hydrate_booking($row);
                    }
                }
            } catch (Throwable) {
                $out['partial'] = true;
            }
        }
    } else {
        $seenReminders = 0;
        foreach ($store->listReminders(true) as $row) {
            if (!is_array($row) || (string) ($row['contact_id'] ?? '') !== $id) {
                continue;
            }
            $out['counts']['reminders']++;
            if ($seenReminders < $cap) {
                $out['reminders'][] = $row;
                $seenReminders++;
            }
        }
    }
    if (!$stop() && flow_kontakt_orders_enabled() && function_exists('flow_purchase_for_contact') && function_exists('flow_purchase_sql_pdo') && flow_purchase_sql_pdo() instanceof PDO) {
        try {
            $pdo = flow_purchase_sql_pdo();
            $out['counts']['orders'] = flow_order_repository()->countForContact($pdo, $id);
        } catch (Throwable) {
            $out['partial'] = true;
        }
        if (!$stop()) {
            try {
                foreach (flow_purchase_for_contact($id, $cap) as $row) {
                    if (is_array($row)) {
                        $out['orders'][] = $row;
                    }
                }
            } catch (Throwable) {
                $out['partial'] = true;
            }
        }
    } elseif (!$stop() && flow_kontakt_orders_enabled() && function_exists('flow_purchase_all')) {
        // Utan köp-PDO ligger ordern i JSON och ska ändå hittas på contact_id.
        $seenOrders = 0;
        try {
            foreach (flow_purchase_all() as $row) {
                if (!is_array($row) || (string) ($row['contact_id'] ?? '') !== $id) {
                    continue;
                }
                $out['counts']['orders']++;
                if ($seenOrders < $cap) {
                    $out['orders'][] = $row;
                    $seenOrders++;
                }
            }
        } catch (Throwable) {
            $out['partial'] = true;
        }
    }
    if (!$store instanceof FlowPdoStore && !$stop()) {
        $seenBooks = 0;
        foreach ($store->listAllBookings() as $row) {
            if (!is_array($row) || (string) ($row['contact_id'] ?? '') !== $id) {
                continue;
            }
            $out['counts']['bookings']++;
            if ($seenBooks < $cap) {
                $out['bookings'][] = $row;
                $seenBooks++;
            }
        }
    }

    return $out;
}
