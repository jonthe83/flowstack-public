<?php

declare(strict_types=1);

/**
 * Folkräkning, länkkarta, batch och ångerhjälpare.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @return array{counts:array<string,int>,ids:array<string,list<int>>,links:array<string,array<string,string>>}
 */
function flow_contacts_sole_census(FlowStore $store): array
{
    return [
        'counts' => flow_contacts_sole_counts($store),
        'ids' => flow_contacts_sole_ids($store),
        'links' => flow_contacts_sole_link_map($store),
    ];
}

/**
 * @return array{reminders:array<string,string>,orders:array<string,string>,bookings:array<string,string>}
 */
function flow_contacts_sole_link_map(FlowStore $store): array
{
    $links = ['reminders' => [], 'orders' => [], 'bookings' => []];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $links['reminders'][(string) (int) ($row['id'] ?? 0)] = flow_contacts_sole_cid($row['contact_id'] ?? null);
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $links['orders'][(string) (int) ($row['reminder_id'] ?? 0)] = flow_contacts_sole_cid($row['contact_id'] ?? null);
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $links['bookings'][(string) (int) ($row['id'] ?? 0)] = flow_contacts_sole_cid($row['contact_id'] ?? null);
        }
    }

    return $links;
}

/**
 * @param array<string, mixed> $beforeLinks
 */
function flow_contacts_sole_links_kept(FlowStore $store, array $beforeLinks): bool
{
    $now = flow_contacts_sole_link_map($store);
    foreach (['reminders', 'orders', 'bookings'] as $kind) {
        $prev = is_array($beforeLinks[$kind] ?? null) ? $beforeLinks[$kind] : [];
        $have = is_array($now[$kind] ?? null) ? $now[$kind] : [];
        foreach ($prev as $id => $cid) {
            $was = flow_contacts_sole_cid($cid);
            $current = flow_contacts_sole_cid($have[(string) $id] ?? null);
            if (!array_key_exists((string) $id, $have) && !array_key_exists((int) $id, $have)) {
                return false;
            }
            if ($was !== '' && $current !== $was) {
                return false;
            }
            if ($was === '' && $current === '') {
                return false;
            }
        }
    }

    return true;
}

function flow_contacts_sole_batch(): string
{
    return bin2hex(random_bytes(8));
}

/** Tom sträng när dry=0 får skriva. Annars ett fel som stoppar körningen. */
function flow_contacts_sole_write_error(FlowStore $store): string
{
    $pdo = flow_contacts_sole_undo_pdo($store);
    if (!$pdo instanceof PDO || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return 'kontakter.sole dry=0 kräver MySQL. JSON-läget kan bara köras torrt.';
    }
    $orders = function_exists('flow_purchase_sql_pdo') ? flow_purchase_sql_pdo() : null;
    if (!$orders instanceof PDO || $orders->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return 'kontakter.sole dry=0 kräver att ordrarna ligger i MySQL. Inget skrevs.';
    }
    if (!function_exists('flow_kontakter_writes_sql_only') || !flow_kontakter_writes_sql_only()) {
        return 'kontakter.sole dry=0 kräver att kontakterna ligger i MySQL. Inget skrevs.';
    }

    return '';
}

function flow_contacts_sole_undo_pdo(?FlowStore $store = null): ?PDO
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    try {
        $pdo = $store->pdo();
    } catch (Throwable) {
        return null;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return null;
    }
    if (function_exists('flow_ensure_contacts_sole_undo')) {
        flow_ensure_contacts_sole_undo($pdo, $driver);
    }

    return $pdo;
}

function flow_contacts_sole_undo_scrub(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $pnrKeys = ['personnummer', 'pnr', 'SocialSecurityNumber', 'owner_pnr', 'huvudsokande_personnummer', 'objekt_personnummer', 'medsokande_personnummer'];
    $dropKeys = ['personnummer_finns', 'OrganisationNumber', 'orgnr', 'organisationsnummer'];
    $out = [];
    foreach ($value as $key => $item) {
        $name = (string) $key;
        if ($name === 'pnr_hmac') {
            if (is_string($item) && preg_match('/\A[0-9a-f]{64}\z/', $item) === 1) {
                $out[$key] = $item;
            }
            continue;
        }
        if (in_array($name, $dropKeys, true)) {
            continue;
        }
        if ($name === 'owner_pnr' && is_array($item)) {
            $list = [];
            foreach ($item as $piece) {
                if (is_string($piece) || is_numeric($piece)) {
                    $hmac = flow_contacts_sole_pnr_hmac((string) $piece);
                    $list[] = $hmac !== '' ? ['pnr_hmac' => $hmac] : '';
                    continue;
                }
                $list[] = flow_contacts_sole_undo_scrub($piece);
            }
            $out[$key] = $list;
            continue;
        }
        if (in_array($name, $pnrKeys, true)) {
            if (is_string($item) || is_numeric($item)) {
                $hmac = flow_contacts_sole_pnr_hmac((string) $item);
                if ($hmac !== '' && !isset($out['pnr_hmac'])) {
                    $out['pnr_hmac'] = $hmac;
                }
            }
            continue;
        }
        $out[$key] = flow_contacts_sole_undo_scrub($item);
    }

    return $out;
}

/** @param array<string, mixed>|null $value */
function flow_contacts_sole_undo_json(?array $value): string
{
    if ($value === null) {
        return 'null';
    }
    $clean = flow_contacts_sole_undo_scrub($value);
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);

    return is_string($json) ? $json : 'null';
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_undo_contact(array $row): array
{
    $clean = flow_contacts_sole_undo_scrub($row);

    return is_array($clean) ? $clean : [];
}

/** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
function flow_contacts_sole_undo_add(string $batch, int $seq, string $kind, string $entity, string $id, ?array $before, ?array $after): bool
{
    if ($batch === '') {
        return false;
    }
    $pdo = flow_contacts_sole_undo_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    $beforeJson = flow_contacts_sole_undo_json($before);
    $afterJson = flow_contacts_sole_undo_json($after);
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO contacts_sole_undo (tenant_id, batch_id, seq, kind, entity, entity_id, before_json, after_json, created_at, undone) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, 0)')
        ->execute([$batch, $seq, $kind, $entity, $id, $beforeJson, $afterJson, $at]);

    return true;
}

/** @return list<array<string, mixed>> */
function flow_contacts_sole_undo_all(): array
{
    $pdo = flow_contacts_sole_undo_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('SELECT id, batch_id, seq, kind, entity, entity_id, before_json, after_json, created_at, undone FROM contacts_sole_undo WHERE tenant_id = ? ORDER BY id ASC');
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        return [];
    }

    return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
}
