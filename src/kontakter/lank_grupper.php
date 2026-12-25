<?php

declare(strict_types=1);

/**
 * Grupper på e-post och telefon, länkåtgärder och granskning.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @param list<array<string, mixed>> $members */
function flow_kontakt_group_email(array $members): string
{
    $pick = static function (array $member, bool $looseOnly) : string {
        if ($looseOnly && (string) ($member['street_key'] ?? '') !== '') {
            return '';
        }
        $email = (string) ($member['email'] ?? '');
        if ($email === '' || flow_kontakt_address_blocked($email)) {
            return '';
        }
        return $email;
    };
    foreach ($members as $member) {
        $email = $pick($member, true);
        if ($email !== '') {
            return $email;
        }
    }
    foreach ($members as $member) {
        $email = $pick($member, false);
        if ($email !== '') {
            return $email;
        }
    }
    return '';
}

/** @param list<array<string, mixed>> $members */
function flow_kontakt_group_phone(array $members): string
{
    $pick = static function (array $member, bool $looseOnly): string {
        if ($looseOnly && (string) ($member['street_key'] ?? '') !== '') {
            return '';
        }
        $phone = (string) ($member['phone'] ?? '');
        if ($phone === '' || flow_kontakt_phone_blocked($phone)) {
            return '';
        }
        return $phone;
    };
    foreach ($members as $member) {
        $phone = $pick($member, true);
        if ($phone !== '') {
            return $phone;
        }
    }
    foreach ($members as $member) {
        $phone = $pick($member, false);
        if ($phone !== '') {
            return $phone;
        }
    }
    return '';
}

/**
 * Samma token som inbox.gp_probe. Anropas från hook.php.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_link_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_kontakter_link($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}

/**
 * Samma svar som torrkörning av kontakter.link. Skriver aldrig.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_link_report_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $input['dry'] = 1;
    $result = flow_kontakter_link($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}

/** Filnamn från kontakter.bak-ögonblicksbilden. Ingen sökväg. */
function flow_kontakt_backup_filename(string $name): bool
{
    if ($name === '' || $name !== basename($name)) {
        return false;
    }
    if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0") || str_contains($name, '..')) {
        return false;
    }
    return preg_match('/^kontakter\.bak-\d{8}-\d{6}(?:-\d+)?\.json$/', $name) === 1;
}

/**
 * Hook kontakter.link_audit. Bara läsning. Listar id.
 * orphans: ingen källa pekar på kontakten.
 * shared_unknown_town: samma gata och nummer, och minst en saknar ort.
 * backup: filnamn i datakatalogen. new_since_backup är id som tillkommit sedan kopian.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_link_audit(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.'];
    }
    $contacts = flow_kontakter_load();
    $pointed = flow_kontakt_pointed_ids($store);
    $orphans = [];
    $byStreet = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? $id);
        if ($id === '') {
            continue;
        }
        if (!isset($pointed[$id])) {
            $orphans[] = $id;
        }
        $streetKey = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if ($streetKey === '') {
            continue;
        }
        $byStreet[$streetKey][] = [
            'id' => $id,
            'unknown' => flow_kontakt_fold_text(flow_kontakt_city_name((string) ($row['city'] ?? ''))) === '',
        ];
    }
    sort($orphans);
    $shared = [];
    foreach ($byStreet as $bucket) {
        if (count($bucket) < 2) {
            continue;
        }
        $unknown = false;
        foreach ($bucket as $item) {
            if (!empty($item['unknown'])) {
                $unknown = true;
                break;
            }
        }
        if (!$unknown) {
            continue;
        }
        foreach ($bucket as $item) {
            $shared[(string) $item['id']] = true;
        }
    }
    $sharedIds = array_keys($shared);
    sort($sharedIds);
    $out = [
        'ok' => true,
        'orphans' => $orphans,
        'shared_unknown_town' => $sharedIds,
    ];
    if (!array_key_exists('backup', $input)) {
        return $out;
    }
    $backup = trim((string) $input['backup']);
    if (!flow_kontakt_backup_filename($backup)) {
        return ['ok' => false, 'error' => 'Ogiltigt filnamn.'];
    }
    $dir = flow_data_dir();
    $realDir = realpath($dir);
    $path = $dir . '/' . $backup;
    $realPath = realpath($path);
    if ($realDir === false || $realPath === false || !is_file($realPath) || dirname($realPath) !== $realDir || basename($realPath) !== $backup) {
        return ['ok' => false, 'error' => 'Kopian saknas.'];
    }
    $payload = json_decode((string) file_get_contents($realPath), true);
    $previous = [];
    $saved = is_array($payload) && is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [];
    foreach ($saved as $id => $row) {
        $savedId = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
        if ($savedId === '') {
            $savedId = trim((string) $id);
        }
        if ($savedId !== '') {
            $previous[$savedId] = true;
        }
    }
    $fresh = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? $id);
        if ($id !== '' && !isset($previous[$id])) {
            $fresh[] = $id;
        }
    }
    sort($fresh);
    $out['backup'] = $backup;
    $out['new_since_backup'] = $fresh;
    return $out;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_link_audit_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_kontakter_link_audit($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}
