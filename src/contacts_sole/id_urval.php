<?php

declare(strict_types=1);

/**
 * Inläsning och urval av kontakt-id för listor.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kontakter för en sida, en fråga mot contacts (id, row_json, street_key).
 * Saknade id lagras som null så listan inte gör om get per rad.
 *
 * @param list<string> $ids
 * @return array<string, array<string, mixed>>
 */
function flow_contacts_sole_load_ids(array $ids): array
{
    $want = [];
    foreach ($ids as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $want[$id] = true;
        }
    }
    if ($want === []) {
        return [];
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'] = [];
    }
    $missing = [];
    foreach (array_keys($want) as $id) {
        if (!array_key_exists($id, $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
            $missing[] = $id;
        }
    }
    if ($missing !== []) {
        $loaded = flow_contacts_sole_fetch_ids($missing);
        foreach ($missing as $id) {
            $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id] = $loaded[$id] ?? null;
        }
    }
    $out = [];
    foreach (array_keys($want) as $id) {
        $row = $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id] ?? null;
        if (is_array($row)) {
            $out[$id] = $row;
        }
    }

    return $out;
}

/**
 * @param list<string> $ids
 * @return array<string, array<string, mixed>>
 */
function flow_contacts_sole_fetch_ids(array $ids): array
{
    $clean = [];
    foreach ($ids as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $clean[$id] = true;
        }
    }
    $ids = array_keys($clean);
    if ($ids === []) {
        return [];
    }
    $out = [];
    $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    $sqlOn = $pdo instanceof PDO && function_exists('flow_kontakter_use_sql') && flow_kontakter_use_sql();
    if ($sqlOn) {
        foreach (array_chunk($ids, 500) as $chunk) {
            try {
                foreach (flow_contacts_sole_select_ids($pdo, $chunk) as $id => $row) {
                    $out[$id] = $row;
                }
            } catch (Throwable) {
                // Tabellen kan saknas när kontakter fortfarande ligger i JSON.
            }
        }
        if (function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source()) {
            return $out;
        }
    }
    $gap = [];
    foreach ($ids as $id) {
        if (!isset($out[$id])) {
            $gap[] = $id;
        }
    }
    if ($gap !== [] && function_exists('flow_kontakter_load')) {
        $all = flow_kontakter_load();
        foreach ($gap as $id) {
            if (isset($all[$id]) && is_array($all[$id])) {
                $out[$id] = $all[$id];
            }
        }
    }

    return $out;
}

/**
 * En SELECT för högst 500 id. street_key och ägarkolumnerna följer med
 * så sök kan träffa dem även när row_json saknar nyckeln.
 *
 * @param list<string> $ids
 * @return array<string, array<string, mixed>>
 */
function flow_contacts_sole_select_ids(PDO $pdo, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_ID_QUERIES'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_ID_QUERIES'] ?? 0) + 1;
    $wide = true;
    try {
        $loaded = flow_contacts_repo($pdo)->selectSoleIds($ids, true);
    } catch (Throwable) {
        $wide = false;
        $GLOBALS['_FLOW_CONTACTS_SOLE_ID_QUERIES'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_ID_QUERIES'] ?? 0) + 1;
        $loaded = flow_contacts_repo($pdo)->selectSoleIds($ids, false);
    }
    $out = [];
    foreach ($loaded as $dbRow) {
        if (!is_array($dbRow)) {
            continue;
        }
        $data = json_decode((string) ($dbRow['row_json'] ?? ''), true);
        if (!is_array($data)) {
            continue;
        }
        $id = trim((string) ($dbRow['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $data['id'] = $id;
        if ($wide) {
            foreach (['street_key', 'owner_email', 'owner_phone', 'owner_name_fold'] as $column) {
                $value = trim((string) ($dbRow[$column] ?? ''));
                if ($value !== '' && trim((string) ($data[$column] ?? '')) === '') {
                    $data[$column] = $value;
                }
                if ($column === 'street_key' && $value !== '') {
                    $data['street_key_column'] = $value;
                }
            }
        }
        $out[$id] = $data;
    }

    return $out;
}
