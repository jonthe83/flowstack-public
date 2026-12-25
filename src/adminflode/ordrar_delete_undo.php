<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/ordrar_parts.php';

// Externa funktioner anropas via af_ordrar_sibling() / af_ordrar_sibling_call() (ordrar_parts.php), så att Flows
// egna versioner används i Flows process och kärnans i övriga.
/**
 * Ångra radering av en order. ordrar.delete mjukraderar (purchases.deleted_at) och sparar först en
 * kopia av raden i SQL-tabellen order_delete_undo. ordrar.restore läser kopian
 * (bara en kort stund efter raderingen), tar bort raderad-markeringen och nollställer
 * deleted_at på raden som ligger kvar (finns den inte läggs kopian tillbaka). Ingen JSON-fil skrivs eller raderas.
 */

/** Hur länge efter raderingen Ångra fungerar på servern. Knappen visas i ca 6 s. */
const AF_ORDRAR_DELETE_UNDO_SECONDS = 900;

function af_ordrar_delete_undo_pdo(?FlowStore $store = null): ?PDO
{
    $pdo = af_ordrar_sibling('purchase_sql_live') !== null ? af_ordrar_sibling_call('purchase_sql_live') : null;
    if (!$pdo instanceof PDO) {
        if (!$store instanceof FlowStore && af_ordrar_sibling('ordrar_resolve_store') !== null) {
            $store = af_ordrar_sibling_call('ordrar_resolve_store');
        }
        if ($store instanceof FlowStore && method_exists($store, 'pdo')) {
            $pdo = $store->pdo();
        }
    }
    if (!$pdo instanceof PDO) {
        return null;
    }
    af_ensure_order_delete_undo($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');

    return $pdo;
}

/** Idempotent. Ingen JSON-fil. */
function af_ensure_order_delete_undo(PDO $pdo, string $driver): void
{
    af_ordrar_sibling_call('order_repository')->ensureOrderDeleteUndo($pdo, $driver);
}


/** Sparar raden före radering. Ett SQL-fel kastar, så raderingen inte går igenom utan Ångra. */
function af_ordrar_delete_undo_save(array $row, bool $hadVunnen, ?FlowStore $store = null): void
{
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0) {
        return;
    }
    $pdo = af_ordrar_delete_undo_pdo($store);
    if (!$pdo instanceof PDO) {
        // Utan SQL (äldre JSON-läge) går raderingen igenom men kan inte ångras.
        return;
    }
    $payload = json_encode(['row' => $row, 'vunnen' => $hadVunnen], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        throw new RuntimeException('Kunde inte spara raderingen.');
    }
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $actor = af_ordrar_sibling('ordrar_deleted_actor') !== null ? af_ordrar_sibling_call('ordrar_deleted_actor') : '';
    af_ordrar_sibling_call('order_repository')->insertDeleteUndo($pdo, $at, $id, mb_substr($actor, 0, 191), $payload);
}

/** Senaste ej återställda kopian inom ångra-fönstret, eller null. */
function af_ordrar_delete_undo_latest(int $reminderId, ?FlowStore $store = null): ?array
{
    $pdo = af_ordrar_delete_undo_pdo($store);
    if (!$pdo instanceof PDO || $reminderId <= 0) {
        return null;
    }
    $hit = af_ordrar_sibling_call('order_repository')->latestDeleteUndo($pdo, $reminderId);
    if (!is_array($hit)) {
        return null;
    }
    $now = function_exists('flow_now') ? strtotime(flow_now()) : time();
    $at = strtotime((string) $hit['created_at']);
    if ($at === false || ($now !== false && $now - $at > AF_ORDRAR_DELETE_UNDO_SECONDS)) {
        return null;
    }
    $data = json_decode((string) $hit['payload'], true);
    if (!is_array($data) || !is_array($data['row'] ?? null)) {
        return null;
    }
    $data['undo_id'] = (int) $hit['id'];

    return $data;
}

/** ordrar.restore: lägger tillbaka den nyss raderade ordern. */
function af_ordrar_restore(array $input, ?FlowStore $store = null): array
{
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        throw new InvalidArgumentException('Ordern finns inte.');
    }
    if (!$store instanceof FlowStore && af_ordrar_sibling('ordrar_resolve_store') !== null) {
        $store = af_ordrar_sibling_call('ordrar_resolve_store');
    }
    if (is_array(af_ordrar_sibling_call('purchase_get', $id))) {
        throw new InvalidArgumentException('Ordern finns redan.');
    }
    $snap = af_ordrar_delete_undo_latest($id, $store);
    if ($snap === null) {
        throw new InvalidArgumentException('Raderingen går inte längre att ångra.');
    }
    $row = $snap['row'];
    $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
    if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    af_ordrar_sibling_call('ordrar_deleted_release', $id);
    $row['reminder_id'] = $id;
    // Mjukraderad rad finns kvar i purchases: nollställ deleted_at i stället för att skapa en ny rad. Saknas raden (hård radering före mjuk) läggs kopian tillbaka.
    $kept = false;
    $pdo = af_ordrar_delete_undo_pdo($store);
    if ($pdo instanceof PDO) {
        $kept = af_ordrar_sibling_call('order_repository')->undeleteRow($pdo, $id);
    }
    if ($kept) {
        af_ordrar_sibling_call('purchase_cache_forget');
        // Samma rensningar som purchase_put gör.
        if (function_exists('flow_ordrar_board_cache_drop')) {
            flow_ordrar_board_cache_drop();
        }
        if (af_ordrar_sibling('purchase_booking_ids_cache_path') !== null) {
            $bookingCache = af_ordrar_sibling_call('purchase_booking_ids_cache_path');
            if (is_file($bookingCache)) {
                @unlink($bookingCache);
            }
        }
        if (af_ordrar_sibling('ordrar_v3_steps_forget') !== null) {
            af_ordrar_sibling_call('ordrar_v3_steps_forget');
        }
        $saved = af_ordrar_sibling_call('purchase_get', $id) ?? $row;
    } else {
        $saved = af_ordrar_sibling_call('purchase_put', $row, true);
    }
    if (!empty($snap['vunnen']) && $store instanceof FlowStore) {
        $reminder = flow_get_reminder($store, $id);
        if (is_array($reminder)) {
            $tags = flow_parse_tags($reminder['tags'] ?? []);
            if (!in_array('vunnen', $tags, true)) {
                $tags[] = 'vunnen';
                flow_update_reminder($store, $id, ['tags' => $tags]);
            }
        }
    }
    if ($pdo instanceof PDO) {
        af_ordrar_sibling_call('order_repository')->markDeleteUndoRestored($pdo, function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'), (int) $snap['undo_id']);
    }

    return $saved;
}
