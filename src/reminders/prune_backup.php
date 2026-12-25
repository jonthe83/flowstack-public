<?php

declare(strict_types=1);

/**
 * Rensning av klara, backuper och raderingsgranskning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Hård radering av klara påminnelser är avstängd.
 * Sidvisning, slutförande och andra automatiska svep får inte anropa deleteReminders.
 */
function flow_prune_completed_reminders(FlowStore $store, bool $force = false): int
{
    unset($store, $force);

    return 0;
}

function flow_prune_completed_reminders_now(FlowStore $store): int
{
    unset($store);

    return 0;
}

/**
 * @return list<string>
 */
function flow_reminders_backup_dirs(): array
{
    $dirs = [];
    foreach ([flow_data_dir(), function_exists('flow_public_data_dir') ? flow_public_data_dir() : ''] as $dir) {
        $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
        if ($dir !== '' && is_dir($dir)) {
            $dirs[$dir] = true;
        }
    }
    if (function_exists('flow_json_path')) {
        $parent = rtrim(str_replace('\\', '/', dirname(flow_json_path())), '/');
        if ($parent !== '' && $parent !== '.' && is_dir($parent)) {
            $dirs[$parent] = true;
        }
    }

    return array_keys($dirs);
}

function flow_reminders_backup_inside(string $file, array $dirs): bool
{
    $real = realpath($file);
    if ($real === false) {
        return false;
    }
    $real = str_replace('\\', '/', $real);
    foreach ($dirs as $dir) {
        $root = realpath($dir);
        if ($root === false) {
            continue;
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($real === $root || str_starts_with($real, $root . '/')) {
            return true;
        }
    }

    return false;
}

/**
 * Nyaste JSON-kopian eller exporten som innehåller påminnelse-id.
 * store.json är exporten. kontakter.bak-* är den daterade kopian med id.
 *
 * @return array{file:string,mtime:int,ids:array<int,true>,booking_ids:array<int,true>}|null
 */
function flow_reminders_newest_backup(): ?array
{
    $dirs = flow_reminders_backup_dirs();
    $patterns = [
        'store.json',
        'store.bak-*.json',
        'reminders.json',
        'reminders.bak-*.json',
        'reminders-export*.json',
        'kontakter.bak-*.json',
    ];
    $bestPath = '';
    $bestMtime = -1;
    $bestName = '';
    foreach ($dirs as $dir) {
        foreach ($patterns as $pattern) {
            $found = glob($dir . '/' . $pattern) ?: [];
            foreach ($found as $file) {
                if (!is_file($file) || !flow_reminders_backup_inside($file, $dirs)) {
                    continue;
                }
                $mtime = (int) filemtime($file);
                $name = basename($file);
                if ($mtime > $bestMtime || ($mtime === $bestMtime && strcmp($name, $bestName) > 0)) {
                    $bestPath = $file;
                    $bestMtime = $mtime;
                    $bestName = $name;
                }
            }
        }
    }
    if ($bestPath === '') {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($bestPath), true);
    if (!is_array($decoded)) {
        return [
            'file' => basename($bestPath),
            'mtime' => $bestMtime,
            'ids' => [],
            'booking_ids' => [],
        ];
    }
    $picked = flow_reminders_ids_from_export($decoded);

    return [
        'file' => basename($bestPath),
        'mtime' => $bestMtime,
        'ids' => $picked['ids'],
        'booking_ids' => $picked['booking_ids'],
    ];
}

/**
 * Bara id. Inga namn, adresser eller anteckningar lämnar funktionen.
 *
 * @param array<string, mixed> $data
 * @return array{ids:array<int,true>,booking_ids:array<int,true>}
 */
function flow_reminders_ids_from_export(array $data): array
{
    $ids = [];
    $bookingIds = [];
    $rows = $data['reminders'] ?? null;
    if (is_array($rows)) {
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                $id = (int) $key;
            }
            if ($id <= 0) {
                continue;
            }
            $ids[$id] = true;
            if ((int) ($row['booking_id'] ?? 0) > 0) {
                $bookingIds[$id] = true;
            }
        }
    }
    $bookings = $data['bookings'] ?? null;
    if (is_array($bookings)) {
        foreach ($bookings as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['reminder_id'] ?? 0);
            if ($id > 0) {
                $bookingIds[$id] = true;
            }
        }
    }

    return ['ids' => $ids, 'booking_ids' => $bookingIds];
}

function flow_reminders_sql_table(PDO $pdo, string $table): bool
{
    return ReminderRepository::tableExists($pdo, $table);
}

function flow_reminders_sql_column(PDO $pdo, string $table, string $column): bool
{
    return ReminderRepository::columnExists($pdo, $table, $column);
}

/**
 * @return array{orders:array<int,true>,bookings:array<int,true>}
 */
function flow_reminders_reference_ids(FlowStore $store): array
{
    $orders = [];
    $bookings = [];
    $noteOrder = static function (int $id, int $bookingId) use (&$orders, &$bookings): void {
        if ($id <= 0) {
            return;
        }
        $orders[$id] = true;
        if ($bookingId > 0) {
            $bookings[$id] = true;
        }
    };
    if ($store instanceof FlowPdoStore) {
        $pdo = $store->pdo();
        if (flow_reminders_sql_table($pdo, 'purchases') && flow_reminders_sql_column($pdo, 'purchases', 'reminder_id')) {
            try {
                foreach (flow_order_repository()->allReminderPayloads($pdo) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $payload = json_decode((string) ($row['payload'] ?? ''), true);
                    $bookingId = is_array($payload) ? (int) ($payload['booking_id'] ?? 0) : 0;
                    $noteOrder((int) ($row['reminder_id'] ?? 0), $bookingId);
                }
            } catch (Throwable) {
                $orders = [];
            }
        }
        if (flow_reminders_sql_column($pdo, 'bookings', 'reminder_id')) {
            try {
                foreach (flow_booking_repository($pdo)->reminderIds() as $id) {
                    if ($id > 0) {
                        $bookings[$id] = true;
                    }
                }
            } catch (Throwable) {
                // Kolumnen gick inte att läsa. Bokningsreferensen från ordern står kvar.
            }
        }

        return ['orders' => $orders, 'bookings' => $bookings];
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $noteOrder((int) ($row['reminder_id'] ?? 0), (int) ($row['booking_id'] ?? 0));
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['reminder_id'] ?? 0);
        if ($id > 0) {
            $bookings[$id] = true;
        }
    }

    return ['orders' => $orders, 'bookings' => $bookings];
}

/**
 * @param array<int, true> $live
 * @param array<int, true> $want
 * @return list<int>
 */
function flow_reminders_missing_ids(array $live, array $want): array
{
    $missing = [];
    foreach (array_keys($want) as $id) {
        $id = (int) $id;
        if ($id > 0 && !isset($live[$id])) {
            $missing[] = $id;
        }
    }
    sort($missing);

    return $missing;
}

/**
 * Hook reminders.deleted_audit. Bara läsning.
 * Jämför id i den levande tabellen med nyaste JSON-kopian och med reminder_id i ordrar och bokningar.
 * all_backups=1 tar nyaste raden per id i alla kopior.
 * Svaret är id och antal. Ingen kundtext, ingen skrivning, inget utskick.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_deleted_audit(FlowStore $store, array $input = []): array
{
    flow_reminders_load_side_files();
    $allBackups = flow_reminders_restore_flag($input['all_backups'] ?? null);
    $live = [];
    $driver = 'json';
    if ($store instanceof FlowPdoStore) {
        $pdo = $store->pdo();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        if (flow_reminders_sql_table($pdo, 'reminders')) {
            foreach (ReminderRepository::query($pdo, 'r7ec375825b') ?: [] as $row) {
                $id = (int) (is_array($row) ? ($row['id'] ?? 0) : 0);
                if ($id > 0) {
                    $live[$id] = true;
                }
            }
        }
    } else {
        foreach (flow_reminders_every($store) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $live[$id] = true;
            }
        }
    }
    $backup = flow_reminders_newest_backup();
    $scannedFiles = null;
    if ($allBackups) {
        $scan = flow_reminders_restore_scan(null, false);
        $scannedFiles = (int) $scan['files'];
        $backupIds = [];
        $backupBookingIds = $scan['booking_ids'];
        foreach ($scan['newest'] as $id => $item) {
            $backupIds[(int) $id] = true;
            if ((int) ($item['booking_id'] ?? 0) > 0) {
                $backupBookingIds[(int) $id] = true;
            }
        }
    } else {
        $backupIds = is_array($backup) ? $backup['ids'] : [];
        $backupBookingIds = is_array($backup) ? $backup['booking_ids'] : [];
    }
    $refs = flow_reminders_reference_ids($store);
    foreach (array_keys($backupBookingIds) as $id) {
        $refs['bookings'][(int) $id] = true;
    }
    $missingBackup = flow_reminders_missing_ids($live, $backupIds);
    $missingOrders = flow_reminders_missing_ids($live, $refs['orders']);
    $missingBookings = flow_reminders_missing_ids($live, $refs['bookings']);
    $union = [];
    foreach ([$missingBackup, $missingOrders, $missingBookings] as $list) {
        foreach ($list as $id) {
            $union[(int) $id] = (int) $id;
        }
    }
    $missing = array_values($union);
    sort($missing);

    $result = [
        'ok' => true,
        'action' => 'reminders.deleted_audit',
        'read_only' => true,
        'dry' => 1,
        'driver' => $driver,
        'live_count' => count($live),
        'backup_file' => is_array($backup) ? (string) $backup['file'] : null,
        'backup_mtime' => is_array($backup) ? (int) $backup['mtime'] : null,
        'backup_count' => count($backupIds),
        'all_backups' => $allBackups ? 1 : 0,
        'orders_count' => count($refs['orders']),
        'bookings_ref_count' => count($refs['bookings']),
        'missing_backup' => $missingBackup,
        'missing_backup_count' => count($missingBackup),
        'missing_orders' => $missingOrders,
        'missing_orders_count' => count($missingOrders),
        'missing_bookings' => $missingBookings,
        'missing_bookings_count' => count($missingBookings),
        'missing' => $missing,
        'missing_count' => count($missing),
    ];
    if ($scannedFiles !== null) {
        $result['files'] = $scannedFiles;
    }

    return $result;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_deleted_audit_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_reminders_deleted_audit($store, $input);
    $result['status'] = 200;

    return $result;
}
