<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/inbox_link/LinkRepository.php';

/**
 * Ångerdata för länkkrokarna (contacts.inbox_strip, data.inkorg_contact_create, contacts.link_by_email) i SQL, per kund
 * (tabellerna inbox_undo_data och inbox_undo_contact). Tidigare JSON-filer i en delad katalog utan kund.
 *
 * Gamla filer migreras additivt: vid en miss i tabellen importeras bara just den efterfrågade gamla filen (INSERT, aldrig
 * överskrivning) och filerna lämnas orörda; de gallras som förut (contacts.inbox_strip tar bort filer äldre än 14 dagar). Filerna är äldre än
 * flerkundsläget och tillhör därför första kunden: bara den kunden läser dem, ingen annan kund når en annan kunds fil.
 */
const FLOW_INBOX_UNDO_LEGACY_TENANT = 1;

/** Repot med tabellerna säkrade (en gång per anslutning, och bara när schema_ddl är på; annars skapar migreringen dem). */
function flow_inbox_undo_repo(PDO $pdo): InboxLinkRepository
{
    static $done = null;
    $done ??= new WeakMap();
    if (!isset($done[$pdo]) && (!function_exists('flow_schema_ddl_allowed') || flow_schema_ddl_allowed())) {
        flow_ensure_inbox_undo_store($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $done[$pdo] = true;
    }

    return flow_inbox_link_repo($pdo);
}

/** Den delade SQL-anslutningen för ångerkataloger som saknar egen PDO (null = ingen SQL). */
function flow_inbox_undo_default_pdo(): ?PDO
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if ($store instanceof FlowPdoStore) {
            return $store->pdo();
        }
        $inkorg = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;

        return $inkorg instanceof FlowPdoInkorgStore ? $inkorg->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Kontakter som en ångerpost rör.
 *
 * @param array<string, mixed> $payload
 * @return list<string>
 */
function flow_inbox_undo_contact_ids(string $kind, array $payload): array
{
    $ids = [];
    if ($kind === 'create') {
        foreach (is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [] as $c) {
            $ids[] = is_array($c) ? trim((string) ($c['id'] ?? '')) : '';
        }
        foreach (is_array($payload['links'] ?? null) ? $payload['links'] : [] as $l) {
            $ids[] = is_array($l) ? trim((string) ($l['contact_id'] ?? '')) : '';
        }
    } else {
        // link_by_email och övriga ångerkataloger (rows[].contact_id)
        foreach (is_array($payload['rows'] ?? null) ? $payload['rows'] : [] as $r) {
            $ids[] = is_array($r) ? trim((string) ($r['contact_id'] ?? '')) : '';
        }
    }

    return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
}

/** @param array<string, mixed> $payload Sant när ångerposten skrevs för den nuvarande kunden. */
function flow_inbox_undo_save(PDO $pdo, string $kind, string $undoId, array $payload): bool
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $undoId) !== 1) {
        return false;
    }
    try {
        return flow_inbox_undo_repo($pdo)->undoDataSave(flow_tenant_param(), $kind, $undoId, $json, time(), flow_inbox_undo_contact_ids($kind, $payload));
    } catch (Throwable $e) {
        error_log('inbox_undo_store: ' . get_class($e));

        return false;
    }
}

/**
 * Ångerposten för den nuvarande kunden, eller null. Saknas den i tabellen importeras just den gamla filen (se överst) och tabellen
 * frågas igen. $legacyDir '' = inga gamla filer för den här sorten.
 *
 * @return array<string, mixed>|null
 */
function flow_inbox_undo_load(PDO $pdo, string $kind, string $undoId, string $legacyDir = ''): ?array
{
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $undoId) !== 1) {
        return null;
    }
    try {
        $tenant = flow_tenant_param();
        $repo = flow_inbox_undo_repo($pdo);
        $raw = $repo->undoDataLoad($tenant, $kind, $undoId);
        if ($raw === null && $legacyDir !== '' && $tenant === FLOW_INBOX_UNDO_LEGACY_TENANT && flow_inbox_undo_import_file($pdo, $kind, $legacyDir, $undoId)) {
            $raw = $repo->undoDataLoad($tenant, $kind, $undoId);
        }
    } catch (Throwable $e) {
        error_log('inbox_undo_store: ' . get_class($e));

        return null;
    }
    $decoded = $raw === null ? null : json_decode($raw, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * Tar bort ångerposten. Finns en gammal fil för posten ($legacyDir, bara första kunden) lämnas en gravsten (payload 'null') i stället,
 * annars skulle nästa läsning importera filen igen och ångringen kunde köras flera gånger. Filen rörs inte.
 */
function flow_inbox_undo_delete(PDO $pdo, string $kind, string $undoId, string $legacyDir = ''): void
{
    try {
        if ($legacyDir !== '' && flow_tenant_param() === FLOW_INBOX_UNDO_LEGACY_TENANT
            && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $undoId) === 1 && is_file(rtrim($legacyDir, '/') . '/' . $undoId . '.json')) {
            flow_inbox_undo_repo($pdo)->undoDataSave(flow_tenant_param(), $kind, $undoId, 'null', time(), []);

            return;
        }
        flow_inbox_undo_repo($pdo)->undoDataDelete(flow_tenant_param(), $kind, $undoId);
    } catch (Throwable $e) {
        error_log('inbox_undo_store: ' . get_class($e));
    }
}

/** Gallring: ångerposter av en sort äldre än $days dagar för den nuvarande kunden. */
function flow_inbox_undo_prune(PDO $pdo, string $kind, int $days): void
{
    try {
        flow_inbox_undo_repo($pdo)->undoDataPrune(flow_tenant_param(), $kind, time() - $days * 86400);
    } catch (Throwable $e) {
        error_log('inbox_undo_store: ' . get_class($e));
    }
}

/**
 * Importerar en gammal JSON-fil (<katalog>/<ångerid>.json) som ångerpost, bara den efterfrågade. Skriver aldrig över en post som redan
 * finns, rör inte filen. Bara första kunden (se överst). Posten får filens ändringstid som created_at, så att gallringen räknar som förut.
 *
 * @return bool sant när posten importerades
 */
function flow_inbox_undo_import_file(PDO $pdo, string $kind, string $dir, string $undoId): bool
{
    $tenant = flow_tenant_param();
    if ($tenant !== FLOW_INBOX_UNDO_LEGACY_TENANT || $dir === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $undoId) !== 1) {
        return false;
    }
    $file = rtrim($dir, '/') . '/' . $undoId . '.json';
    if (!is_file($file)) {
        return false;
    }
    $payload = json_decode((string) file_get_contents($file), true);
    $json = is_array($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;

    return is_string($json) && flow_inbox_undo_repo($pdo)->undoDataSave($tenant, $kind, $undoId, $json, (int) (filemtime($file) ?: time()), flow_inbox_undo_contact_ids($kind, $payload), false);
}
