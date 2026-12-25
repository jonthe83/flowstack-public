<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/esign_store.php';

/**
 * Filter för dolda mallar. Före migreringen saknas kolumnen: då visas alla mallar i stället för ingen.
 */
function flow_esign_templates_live_sql(PDO $pdo): string
{
    $seen = flow_pdo_cache('esign_templates_archived_col');
    if (!isset($seen[$pdo]) && flow_esign_store_has_column($pdo, 'esign_templates', 'archived_at')) {
        $seen[$pdo] = true; // bara ett ja cachas, så en migrering under körningen slår igenom
    }

    return isset($seen[$pdo]) ? ' AND archived_at = \'\'' : '';
}

/**
 * @return list<array<string, mixed>>
 */
function flow_esign_templates(string $company = ''): array
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        flow_esign_store_ensure($pdo);
        $table = flow_esign_sql_ident($pdo, 'esign_templates');
        $tenantSql = 'SELECT id, name, company, created_by, created_at, title, filename FROM ' . $table . ' WHERE tenant_id = ?' . flow_esign_templates_live_sql($pdo) . ' ORDER BY id DESC LIMIT 40';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowCompany = strtolower(trim((string) ($row['company'] ?? '')));
        if ($company !== '' && $rowCompany !== '' && $rowCompany !== $company) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_template_save(array $doc, string $name): string
{
    if (!flow_esign_is_v2($doc)) {
        return 'hittades';
    }
    $token = (string) ($doc['token'] ?? '');
    $path = function_exists('fullmakt_original_pdf_path') ? fullmakt_original_pdf_path($token) : '';
    if ($path === '' || !is_readable($path)) {
        return 'saknas';
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || $bytes === '') {
        return 'saknas';
    }
    if (strlen($bytes) > 12 * 1024 * 1024) {
        return 'storlek';
    }
    $name = trim(str_replace(["\r", "\n", "\0"], ' ', $name));
    if ($name === '') {
        $name = trim((string) ($doc['title'] ?? 'Mall'));
    }
    if (function_exists('mb_substr')) {
        $name = mb_substr($name, 0, 160, 'UTF-8');
    } else {
        $name = substr($name, 0, 160);
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return 'hittades';
    }
    flow_esign_store_ensure($pdo);
    $company = strtolower(trim((string) ($doc['company'] ?? '')));
    $by = trim((string) ($doc['uploaded_by'] ?? ''));
    $title = trim((string) ($doc['title'] ?? $name));
    $filename = trim((string) ($doc['source_name'] ?? 'dokument.pdf'));
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_templates');
        $tenantSql = 'INSERT INTO ' . $table . ' (tenant_id, name, company, created_by, created_at, title, filename, pdf) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?)';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([$name, $company, flow_esign_clip($by, 191), gmdate('Y-m-d\TH:i:s\Z'), flow_esign_clip($title, 200), flow_esign_clip($filename, 180), $bytes]);
        $id = (int) $pdo->lastInsertId();
        $signers = flow_esign_signers($token);
        $orderOf = [];
        $roleTable = flow_esign_sql_ident($pdo, 'esign_template_signers');
        // Före migreringen saknas email-kolumnen: mallen sparas då utan adresser.
        $hasEmail = flow_esign_store_has_column($pdo, 'esign_template_signers', 'email');
        // Före migreringen saknas name-kolumnen: namnet sparas då inte (som email).
        $hasName = flow_esign_store_has_column($pdo, 'esign_template_signers', 'name');
        $tenantSql = 'INSERT INTO ' . $roleTable . ' (tenant_id, template_id, order_no, role, require_otp' . ($hasEmail ? ', email' : '') . ($hasName ? ', name' : '') . ') VALUES (' . flow_tenant_sql_id() . ',?,?,?,?' . ($hasEmail ? ',?' : '') . ($hasName ? ',?' : '') . ')';
        $roleStmt = $pdo->prepare($tenantSql);
        // Dubbla ordningsnummer: fälten pekar på signatärens plats (1, 2 …). Annars som förut: ordningsnumret.
        $orderNos = array_map(static fn (array $s): int => max(1, (int) ($s['order_no'] ?? 1)), $signers);
        $byPlace = count(array_unique($orderNos)) < count($orderNos);
        $slot = 0;
        foreach ($signers as $signer) {
            $order = max(1, (int) ($signer['order_no'] ?? 1));
            $role = (string) ($signer['role'] ?? 'signer') === 'viewer' ? 'viewer' : 'signer';
            $row = [$id, $order, $role, !empty($signer['require_otp']) ? 1 : 0];
            if ($hasEmail) {
                $row[] = flow_esign_clip(trim((string) ($signer['email'] ?? '')), 160);
            }
            if ($hasName) {
                $row[] = flow_esign_clip(trim((string) ($signer['name'] ?? '')), 160);
            }
            $roleStmt->execute($row);
            $orderOf[(int) ($signer['id'] ?? 0)] = $byPlace ? ++$slot : $order;
        }
        if ($signers === []) {
            $roleStmt->execute(array_merge([$id, 1, 'signer', 0], $hasEmail ? [''] : [], $hasName ? [''] : []));
        }
        $fieldTable = flow_esign_sql_ident($pdo, 'esign_template_fields');
        // Tabeller som ännu inte migrerats saknar label: mallen sparas då utan etiketter.
        $hasLabel = flow_esign_store_has_column($pdo, 'esign_template_fields', 'label');
        $tenantSql = 'INSERT INTO ' . $fieldTable . ' (tenant_id, template_id, signer_order, page, x, y, w, h, unit, type, required' . ($hasLabel ? ', label' : '') . ') VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?,?' . ($hasLabel ? ',?' : '') . ')';
        $fieldStmt = $pdo->prepare($tenantSql);
        foreach (flow_esign_fields($token) as $field) {
            $order = $orderOf[(int) ($field['signer_id'] ?? 0)] ?? 1;
            $fieldRow = [
                $id,
                $order,
                (int) ($field['page'] ?? 1),
                (float) ($field['x'] ?? 0),
                (float) ($field['y'] ?? 0),
                (float) ($field['w'] ?? 0),
                (float) ($field['h'] ?? 0),
                (string) ($field['unit'] ?? 'pct') === 'pt' ? 'pt' : 'pct',
                flow_esign_clip((string) ($field['type'] ?? 'signature'), 16),
                empty($field['required']) ? 0 : 1,
            ];
            if ($hasLabel) {
                $fieldRow[] = flow_esign_clip((string) ($field['label'] ?? ''), 80);
            }
            $fieldStmt->execute($fieldRow);
        }
    } catch (Throwable) {
        return 'hittades';
    }

    return 'mall';
}

/**
 * @return array{code:string,public:string}
 */
function flow_esign_template_start(int $id): array
{
    $empty = ['code' => 'hittades', 'public' => ''];
    if ($id < 1 || !function_exists('flow_esign_create_draft')) {
        return $empty;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return $empty;
    }
    try {
        flow_esign_store_ensure($pdo);
        $stmt = $pdo->prepare('SELECT * FROM ' . flow_esign_sql_ident($pdo, 'esign_templates') . ' WHERE tenant_id = ? AND id = ?' . flow_esign_templates_live_sql($pdo));
        $stmt->execute([flow_tenant_param(), $id]);
        $tpl = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return $empty;
    }
    if (!is_array($tpl)) {
        return $empty;
    }
    $company = '';
    if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_normalize_company')) {
        $company = strtolower((string) (flow_normalize_company($_SESSION['flow_company'] ?? null) ?? ''));
    }
    $tplCompany = strtolower(trim((string) ($tpl['company'] ?? '')));
    if ($company !== '' && $tplCompany !== '' && $company !== $tplCompany) {
        return ['code' => 'nekad', 'public' => ''];
    }
    $bytes = $tpl['pdf'] ?? '';
    if (!is_string($bytes) || $bytes === '') {
        return $empty;
    }
    // Mallen sparar roller och fält, inte adresser. Inloggad användares e-post är inte signerare.
    $email = '';
    $filename = trim((string) ($tpl['filename'] ?? 'mall.pdf'));
    if ($filename === '') {
        $filename = 'mall.pdf';
    }
    try {
        $doc = flow_esign_create_draft($bytes, $filename, $email, '', '');
    } catch (Throwable) {
        return ['code' => 'pdf_trasig', 'public' => ''];
    }
    $token = (string) ($doc['token'] ?? '');
    if ($token === '') {
        return $empty;
    }
    $doc['title'] = flow_esign_clip(trim((string) ($tpl['name'] ?? '')) !== '' ? (string) $tpl['name'] : (string) ($tpl['title'] ?? $doc['title'] ?? 'Dokument'), 200);
    try {
        // Före migreringen saknas email-kolumnen: adressen är då tom.
        $emailCol = flow_esign_store_has_column($pdo, 'esign_template_signers', 'email') ? ', email' : '';
        $nameCol = flow_esign_store_has_column($pdo, 'esign_template_signers', 'name') ? ', name' : '';
        $sqlRoles = 'SELECT order_no, role, require_otp' . $emailCol . $nameCol . ' FROM ' . flow_esign_sql_ident($pdo, 'esign_template_signers') . ' WHERE tenant_id = ? AND template_id = ?'; // tabellnamn ur kod
        $roles = $pdo->prepare($sqlRoles);
        $roles->execute([flow_tenant_param(), $id]);
        $roleRows = $roles->fetchAll(PDO::FETCH_ASSOC);
        flow_esign_signers_delete_doc($token);
        $bySlot = [];
        $byOrder = [];
        // Samma regel som vid sparandet: dubbla ordningsnummer betyder att fälten pekar på plats.
        $orderNos = [];
        if (is_array($roleRows)) {
            foreach ($roleRows as $role) {
                if (is_array($role)) {
                    $orderNos[] = max(1, (int) ($role['order_no'] ?? 1));
                }
            }
        }
        $byPlace = count(array_unique($orderNos)) < count($orderNos);
        if (is_array($roleRows) && $roleRows !== []) {
            $slot = 0;
            foreach ($roleRows as $role) {
                if (!is_array($role)) {
                    continue;
                }
                $slot++;
                $order = max(1, (int) ($role['order_no'] ?? 1));
                $inserted = flow_esign_signer_insert([
                    'doc_token' => $token,
                    'order_no' => $order,
                    'name' => trim((string) ($role['name'] ?? '')), // mallens namn; aldrig inloggad användares
                    'email' => trim((string) ($role['email'] ?? '')), // aldrig inloggad användares e-post
                    'role' => (string) ($role['role'] ?? 'signer') === 'viewer' ? 'viewer' : 'signer',
                    'require_otp' => !empty($role['require_otp']) ? 1 : 0,
                    'status' => 'draft',
                ]);
                $bySlot[$slot] = (int) ($inserted['id'] ?? 0);
                $byOrder[$order] = (int) ($inserted['id'] ?? 0);
            }
        }
        $fields = $pdo->prepare('SELECT * FROM ' . flow_esign_sql_ident($pdo, 'esign_template_fields') . ' WHERE tenant_id = ? AND template_id = ? ORDER BY id');
        $fields->execute([flow_tenant_param(), $id]);
        $fieldRows = $fields->fetchAll(PDO::FETCH_ASSOC);
        $mapped = [];
        if (is_array($fieldRows)) {
            foreach ($fieldRows as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $order = max(1, (int) ($field['signer_order'] ?? 1));
                $sid = (int) ($byPlace ? ($bySlot[$order] ?? 0) : ($byOrder[$order] ?? 0));
                if ($sid < 1) {
                    continue;
                }
                $mapped[] = [
                    'signer_id' => $sid,
                    'page' => (int) ($field['page'] ?? 1),
                    'x' => (float) ($field['x'] ?? 0),
                    'y' => (float) ($field['y'] ?? 0),
                    'w' => (float) ($field['w'] ?? 0),
                    'h' => (float) ($field['h'] ?? 0),
                    'unit' => (string) ($field['unit'] ?? 'pct'),
                    'type' => (string) ($field['type'] ?? 'signature'),
                    'required' => empty($field['required']) ? 0 : 1,
                    'label' => (string) ($field['label'] ?? ''),
                ];
            }
        }
        if ($mapped !== []) {
            flow_esign_fields_replace($token, $mapped);
        }
        if (function_exists('fullmakt_save_pending')) {
            fullmakt_save_pending($doc);
        }
    } catch (Throwable) {
        return ['code' => 'hittades', 'public' => ''];
    }
    $public = function_exists('flow_esign_public_id') ? flow_esign_public_id($doc) : '';

    return ['code' => 'mallstart', 'public' => $public];
}

/**
 * Döljer mallen från listan. Raden raderas inte, och bara egen tenant kan dölja den.
 */
function flow_esign_template_archive(int $id): string
{
    if ($id < 1) {
        return 'hittades';
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return 'hittades';
    }
    try {
        flow_esign_store_ensure($pdo);
        // Samma företagsregel som vid mallstart: mall för annat bolag än sessionens får inte döljas.
        $own = $pdo->prepare('SELECT company FROM ' . flow_esign_sql_ident($pdo, 'esign_templates') . ' WHERE tenant_id = ? AND id = ?');
        $own->execute([flow_tenant_param(), $id]);
        $row = $own->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return 'hittades';
        }
        $company = '';
        if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_normalize_company')) {
            $company = strtolower((string) (flow_normalize_company($_SESSION['flow_company'] ?? null) ?? ''));
        }
        $tplCompany = strtolower(trim((string) ($row['company'] ?? '')));
        if ($company !== '' && $tplCompany !== '' && $company !== $tplCompany) {
            return 'nekad';
        }
        $stmt = $pdo->prepare('UPDATE ' . flow_esign_sql_ident($pdo, 'esign_templates') . ' SET archived_at = ? WHERE tenant_id = ? AND id = ? AND archived_at = \'\'');
        $stmt->execute([gmdate('Y-m-d\TH:i:s\Z'), flow_tenant_param(), $id]);
        $done = $stmt->rowCount() > 0;
    } catch (Throwable) {
        return 'hittades';
    }

    return $done ? 'mallborttagen' : 'hittades';
}
