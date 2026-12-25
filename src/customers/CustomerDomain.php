<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CustomerRepository.php';
require_once dirname(__DIR__) . '/bookings/repository.php';

/**
 * Regler för kundraden: hitta eller skapa på namn, och nyckeln mot kontakten.
 * SQL ligger i repositoryt. Inget utskick.
 */

function flow_customer_domain_load_copies(): void
{
    if (!function_exists('flow_contacts_copies_dry')) {
        require_once dirname(__DIR__) . '/contacts_copies.php';
    }
}

function flow_customers_contact_key_marker_key(): string
{
    return 'customers_contact_key';
}

function flow_customers_contact_key_dir(): string
{
    flow_customer_domain_load_copies();
    $base = flow_contacts_copies_dir();

    return $base === '' ? '' : dirname($base) . '/customers-contact-key';
}

function flow_customers_contact_key_has_column(PDO $pdo): bool
{
    return flow_customer_repository($pdo)->hasContactColumn();
}

function flow_customers_contact_key_has_index(PDO $pdo): bool
{
    return flow_customer_repository($pdo)->hasContactIndex();
}

function flow_customers_contact_key_ensure_index(PDO $pdo): void
{
    flow_customer_repository($pdo)->ensureContactIndex();
}

/** @return array<string, mixed>|null */
function flow_customers_contact_key_marker(PDO $pdo): ?array
{
    return flow_customer_repository($pdo)->readMarker(flow_customers_contact_key_marker_key());
}

/** @param array<string, mixed>|null $marker */
function flow_customers_contact_key_marker_save(PDO $pdo, ?array $marker): void
{
    flow_customer_repository($pdo)->writeMarker(flow_customers_contact_key_marker_key(), $marker);
}

/**
 * @return array{set:array<int,string>,ambiguous:list<int>,shared:list<int>,already:int,print:string}
 */
function flow_customers_contact_key_plan(PDO $pdo): array
{
    flow_customer_domain_load_copies();
    $repo = flow_customer_repository($pdo);
    $hasCol = $repo->hasContactColumn();
    $current = [];
    $skip = [];
    foreach ($repo->planRows($hasCol) as $row) {
        $id = (int) $row['id'];
        $current[$id] = $hasCol ? trim((string) ($row['contact_id'] ?? '')) : '';
        if (flow_contacts_copies_is_placeholder((string) $row['name'], true)) {
            $skip[$id] = true;
        }
    }
    $seen = [];
    foreach (flow_booking_repository($pdo)->contactPairs() as $row) {
        $seen[(int) $row['customer_id']][trim((string) $row['contact_id'])] = true;
    }
    $set = [];
    $ambiguous = [];
    $already = 0;
    $byContact = [];
    foreach ($current as $id => $have) {
        if ($have !== '') {
            $already++;
            $byContact[$have][$id] = true;
            continue;
        }
        if (isset($skip[$id]) || !isset($seen[$id])) {
            continue;
        }
        if (count($seen[$id]) !== 1) {
            $ambiguous[] = $id;
            continue;
        }
        $set[$id] = (string) array_key_first($seen[$id]);
        $byContact[$set[$id]][$id] = true;
    }
    // Pekar flera kunder på samma kontakt får ingen av dem nyckeln.
    $shared = [];
    foreach ($set as $id => $contactId) {
        if (count($byContact[$contactId]) > 1) {
            $shared[] = $id;
            unset($set[$id]);
        }
    }
    ksort($set);

    return ['set' => $set, 'ambiguous' => $ambiguous, 'shared' => $shared, 'already' => $already, 'print' => hash('sha256', (string) json_encode([$current, $seen, $skip]))];
}

/** @return array{path:string,sha256:string}|null */
function flow_customers_contact_key_write_backup(string $batch, array $payload): ?array
{
    flow_customer_domain_load_copies();
    $dir = flow_customers_contact_key_dir();
    if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
        return null;
    }
    @chmod($dir, 0700);
    $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
    $path = $dir . '/' . $batch . '.json';
    $sha = hash('sha256', $json);
    foreach ([$path => $json, $dir . '/' . $batch . '.sha256' => $sha] as $file => $body) {
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $body) === false || !flow_contacts_copies_chmod($tmp, 0600) || !@rename($tmp, $file)) {
            @unlink($tmp);
            @unlink($path);

            return null;
        }
    }

    return ['path' => 'data/.private/customers-contact-key/' . $batch . '.json', 'sha256' => $sha];
}

function flow_customers_contact_key_lock(PDO $pdo, bool $on, bool $ok = true): void
{
    flow_booking_repository($pdo)->lockCustomerKey($on, $ok);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_customer_domain_contact_key(array $input, ?FlowStore $store = null): array
{
    flow_customer_domain_load_copies();
    $dry = flow_contacts_copies_dry($input);
    $base = ['ok' => true, 'action' => 'contacts.customers_contact_key', 'dry' => $dry, 'written' => false, 'batch_id' => '', 'sent' => 0];
    $pdo = $store instanceof FlowPdoStore ? $store->pdo() : (function_exists('flow_data_pdo') ? flow_data_pdo() : null);
    if (!$pdo instanceof PDO) {
        return $base + ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    $repo = flow_customer_repository($pdo);
    $plan = flow_customers_contact_key_plan($pdo);
    $base += [
        'column' => $repo->hasContactColumn(),
        'set' => count($plan['set']),
        'set_ids' => array_slice(array_keys($plan['set']), 0, 200),
        'already' => $plan['already'],
        'ambiguous' => ['count' => count($plan['ambiguous']), 'ids' => array_slice($plan['ambiguous'], 0, 200)],
        'shared' => ['count' => count($plan['shared']), 'ids' => array_slice($plan['shared'], 0, 200)],
        'marker' => flow_customers_contact_key_marker($pdo) !== null,
    ];
    if ($dry) {
        return $base;
    }
    if ($plan['set'] === [] && $base['column']) {
        try {
            flow_customers_contact_key_ensure_index($pdo);
        } catch (Throwable $e) {
            error_log('contacts.customers_contact_key index: ' . get_class($e));

            return array_merge($base, ['ok' => false, 'error' => 'Indexet gick inte att skapa. Kör igen.', 'status' => 500]);
        }
        if (!$base['marker']) {
            flow_customers_contact_key_marker_save($pdo, ['at' => date('c'), 'batch_id' => '']);
        }

        return array_merge($base, ['already_done' => true, 'written' => !$base['marker'], 'marker' => true]);
    }
    $batch = bin2hex(random_bytes(8));
    $added = !$base['column'];
    $payload = ['batch_id' => $batch, 'at' => date('c'), 'added_column' => $added, 'rows' => []];
    foreach ($plan['set'] as $id => $contactId) {
        $payload['rows'][] = ['id' => $id, 'prev' => '', 'set' => $contactId];
    }
    $backup = flow_customers_contact_key_write_backup($batch, $payload);
    if ($backup === null) {
        return array_merge($base, ['ok' => false, 'error' => 'Backupen gick inte att skriva.', 'status' => 500]);
    }
    $base['batch_id'] = $batch;
    $base['backup'] = $backup;
    try {
        if ($added) {
            $repo->addContactColumn();
        }
        flow_customers_contact_key_ensure_index($pdo);
        $hook = $GLOBALS['_FLOW_CUSTKEY_BEFORE_LOCK'] ?? null;
        if (is_callable($hook)) {
            $hook($pdo);
        }
        flow_customers_contact_key_lock($pdo, true);
        $again = flow_customers_contact_key_plan($pdo);
        if ($again['set'] !== $plan['set']) {
            flow_customers_contact_key_lock($pdo, false, false);

            return array_merge($base, ['ok' => false, 'error' => 'Kunder eller bokningar ändrades. Kör igen.', 'written' => $added, 'status' => 409]);
        }
        $repo->assignEmptyContacts($plan['set']);
        flow_customers_contact_key_marker_save($pdo, ['at' => date('c'), 'batch_id' => $batch]);
        flow_customers_contact_key_lock($pdo, false, true);
    } catch (Throwable $e) {
        try {
            flow_customers_contact_key_lock($pdo, false, false);
        } catch (Throwable) {
        }
        error_log('contacts.customers_contact_key stoppade: ' . get_class($e));

        return array_merge($base, ['ok' => false, 'error' => 'Körningen stoppade. Kör igen eller undo.', 'written' => true, 'status' => 500]);
    }

    return array_merge($base, ['written' => true, 'marker' => true]);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_customer_domain_contact_key_undo(array $input, ?FlowStore $store = null): array
{
    $refused = function_exists('flow_schema_ddl_refuse_hook')
        ? flow_schema_ddl_refuse_hook('contacts.customers_contact_key_undo')
        : null;
    if ($refused !== null) {
        return $refused;
    }
    flow_customer_domain_load_copies();
    $dry = flow_contacts_copies_dry($input);
    $batch = trim((string) ($input['batch_id'] ?? ''));
    $base = ['ok' => true, 'action' => 'contacts.customers_contact_key_undo', 'dry' => $dry, 'written' => false, 'batch_id' => $batch, 'sent' => 0];
    $pdo = $store instanceof FlowPdoStore ? $store->pdo() : (function_exists('flow_data_pdo') ? flow_data_pdo() : null);
    if (!$pdo instanceof PDO) {
        return $base + ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    if (preg_match('/\A[a-f0-9]{16}\z/', $batch) !== 1) {
        return array_merge($base, ['ok' => false, 'error' => 'batch_id saknas.', 'status' => 422]);
    }
    $dir = flow_customers_contact_key_dir();
    $raw = is_file($dir . '/' . $batch . '.json') ? (string) file_get_contents($dir . '/' . $batch . '.json') : '';
    $want = is_file($dir . '/' . $batch . '.sha256') ? trim((string) file_get_contents($dir . '/' . $batch . '.sha256')) : '';
    $given = strtolower(trim((string) ($input['sha256'] ?? '')));
    if ($raw === '') {
        return array_merge($base, ['ok' => false, 'error' => 'Backupen finns inte.', 'status' => 404]);
    }
    $sha = hash('sha256', $raw);
    if ($want === '' || !hash_equals($want, $sha) || ($given !== '' && !hash_equals($given, $sha))) {
        return array_merge($base, ['ok' => false, 'error' => 'Backupens sha256 stämmer inte. Inget skrevs.', 'status' => 409]);
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload) || !is_array($payload['rows'] ?? null)) {
        return array_merge($base, ['ok' => false, 'error' => 'Backupen går inte att läsa.', 'status' => 409]);
    }
    $hasCol = flow_customers_contact_key_has_column($pdo);
    if ($dry) {
        return flow_customers_contact_key_undo_locked($pdo, $payload, $batch, $hasCol, true, $base);
    }
    try {
        flow_customers_contact_key_lock($pdo, true);
        $result = flow_customers_contact_key_undo_locked($pdo, $payload, $batch, $hasCol, false, $base);
        flow_customers_contact_key_lock($pdo, false, true);
    } catch (Throwable $e) {
        try {
            flow_customers_contact_key_lock($pdo, false, false);
        } catch (Throwable) {
        }
        error_log('contacts.customers_contact_key_undo stoppade: ' . get_class($e));

        return array_merge($base, ['ok' => false, 'error' => 'Undo stoppade. Kör igen.', 'status' => 500]);
    }

    return $result;
}

/**
 * Undo under låset. Kunder som skapats per kontakt (namn «· id») räknas upp men lämnas:
 * bokningar kan peka på dem.
 *
 * @param array<string, mixed> $payload
 * @param array<string, mixed> $base
 * @return array<string, mixed>
 */
function flow_customers_contact_key_undo_locked(PDO $pdo, array $payload, string $batch, bool $hasCol, bool $dry, array $base): array
{
    flow_customer_domain_load_copies();
    $repo = flow_customer_repository($pdo);
    $restore = [];
    $kept = [];
    $now = [];
    $perContact = [];
    if ($hasCol) {
        $label = flow_contacts_copies_customer_label();
        foreach ($repo->undoRows() as $r) {
            $now[(int) $r['id']] = trim((string) $r['contact_id']);
            if ($now[(int) $r['id']] !== '' && str_starts_with((string) $r['name'], $label . ' ')) {
                $perContact[(int) $r['id']] = true;
            }
        }
    }
    foreach ($payload['rows'] as $row) {
        $id = (int) ($row['id'] ?? 0);
        if (($now[$id] ?? null) === (string) ($row['set'] ?? '')) {
            $restore[$id] = (string) ($row['prev'] ?? '');
            unset($perContact[$id]);
        } else {
            $kept[] = $id;
        }
    }
    $perContact = array_keys($perContact);
    sort($perContact);
    $base += [
        'restore' => count($restore),
        'kept' => ['count' => count($kept), 'ids' => array_slice($kept, 0, 200)],
        'per_contact_customers' => ['count' => count($perContact), 'ids' => array_slice($perContact, 0, 200)],
    ];
    if ($dry) {
        return $base;
    }
    $repo->restoreContacts($restore, $now);
    $dropped = !empty($payload['added_column']) && $hasCol && $repo->dropAddedContactColumn();
    $marker = flow_customers_contact_key_marker($pdo);
    if ($marker !== null && (string) ($marker['batch_id'] ?? '') === $batch) {
        flow_customers_contact_key_marker_save($pdo, null);
    }

    return array_merge($base, ['written' => true, 'column_dropped' => $dropped]);
}

/**
 * @return array<string, mixed>
 */
function flow_customer_domain_for_contact(FlowStore $store, string $contactId): array
{
    flow_customer_domain_load_copies();
    $contactId = trim($contactId);
    if ($contactId !== '' && $store instanceof FlowPdoStore && flow_customers_contact_key_marker($store->pdo()) !== null) {
        $hit = $store->findCustomerByContact($contactId);
        if (is_array($hit)) {
            return flow_customer_for_contact_view($hit, $contactId);
        }
        $label = flow_contacts_copies_customer_label() . ' ' . $contactId;
        $row = $store->findCustomerByName($label);
        if (!is_array($row)) {
            try {
                $row = $store->insertCustomer($label, function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'));
            } catch (Throwable) {
                // En annan körning hann skapa samma namn (unikt index): läs om.
                $row = $store->findCustomerByName($label);
            }
        }
        if (!is_array($row)) {
            return flow_contacts_copies_placeholder_customer($store);
        }
        flow_customer_repository($store->pdo())->setContactIfEmpty((int) $row['id'], $contactId);

        return flow_customer_for_contact_view($store->findCustomerByContact($contactId) ?? $row, $contactId);
    }

    return flow_contacts_copies_placeholder_customer($store);
}

/**
 * Byter platshållarnamnet («·» eller «· id») mot kontaktens namn i minnet. Tabellen ändras inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_customer_for_contact_view(array $row, string $contactId): array
{
    flow_customer_domain_load_copies();
    $label = flow_contacts_copies_customer_label();
    $name = (string) ($row['name'] ?? '');
    if ($name !== $label && $name !== $label . ' ' . $contactId) {
        return $row;
    }
    $contact = function_exists('flow_contacts_sole_linked_contact') ? flow_contacts_sole_linked_contact($contactId) : null;
    if (is_array($contact) && function_exists('flow_contacts_sole_view_from_contact')) {
        $shown = trim((string) (flow_contacts_sole_view_from_contact($contact)['name'] ?? ''));
        if ($shown !== '') {
            $row['name'] = $shown;
        }
    }

    return $row;
}

/** @return array<string, mixed> */
function flow_customer_domain_find_or_create(FlowStore $store, string $name): array
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Vem är bokningen åt?');
    }
    if ($store instanceof FlowPdoStore) {
        $repo = flow_customer_repository($store->pdo());
        $row = $repo->findByName($name);
        if ($row) {
            return $row;
        }

        return $repo->insert($name, flow_now());
    }
    $row = $store->findCustomerByName($name);
    if ($row) {
        return $row;
    }

    return $store->insertCustomer($name, flow_now());
}

/** @return list<array<string, mixed>> */
function flow_customer_domain_list(FlowStore $store): array
{
    if ($store instanceof FlowPdoStore) {
        return flow_customer_repository($store->pdo())->list();
    }

    return $store->listCustomers();
}
