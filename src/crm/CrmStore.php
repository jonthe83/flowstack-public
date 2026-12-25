<?php

declare(strict_types=1);

/**
 * Läsning och skrivning av contact_relation. Varje fråga har tenant_id = ? och LIMIT; bundna parametrar.
 * Manuell vinner alltid: crm_relation_set_auto skriver aldrig över en rad med source 'manuell'.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmRelations.php';
require_once dirname(__DIR__) . '/contacts/ContactRepository.php';

/** Kontaktfrågorna (contacts, contact_emails) ligger i ContactRepository. */
function crm_contacts(PDO $pdo): ContactRepository
{
    return ContactRepository::on($pdo);
}

/** @return array{contact_id: string, relation: string, source: string, confidence: int, reason: string, step: string, set_by: string, updated_at: string}|null */
function crm_relation_get(PDO $pdo, int $tenant, string $contactId): ?array
{
    $st = $pdo->prepare('SELECT contact_id, relation, source, confidence, reason, step, set_by, updated_at FROM contact_relation WHERE tenant_id = ? AND contact_id = ? LIMIT 1');
    $st->execute([$tenant, $contactId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!is_array($row)) {
        return null;
    }
    $row['confidence'] = (int) $row['confidence'];

    return $row;
}

/**
 * Kontakter med relation. $filter = ett relationsvärde, annars alla; 'okänd' tar även kontakter utan rad.
 *
 * @return list<array{contact_id: string, name: string, relation: string, source: string, confidence: int}>
 */
function crm_relation_list(PDO $pdo, int $tenant, string $filter = '', int $limit = 50, int $offset = 0): array
{
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    if ($filter !== '' && $filter !== 'okänd' && !crm_relation_valid($filter)) {
        return [];
    }
    $out = [];
    foreach (crm_contacts($pdo)->crmList($tenant, $filter, $limit, $offset) as $row) {
        $name = '';
        $json = json_decode((string) $row['row_json'], true);
        if (is_array($json) && function_exists('flow_kontakt_row_name')) {
            $name = flow_kontakt_row_name($json);
        }
        $out[] = [
            'contact_id' => (string) $row['contact_id'],
            'name' => $name !== '' ? $name : (string) $row['owner_name_fold'],
            'relation' => (string) $row['relation'],
            'source' => (string) $row['source'],
            'confidence' => (int) $row['confidence'],
        ];
    }

    return $out;
}

/**
 * Antal per relation. Kontakter utan rad räknas som okänd.
 *
 * @return array<string, int> alla relationer finns som nyckel, plus 'alla'
 */
function crm_relation_counts(PDO $pdo, int $tenant): array
{
    $counts = array_fill_keys(array_keys(CRM_RELATIONS), 0);
    $repo = crm_contacts($pdo);
    foreach ($repo->crmRelationGroups($tenant) as $row) {
        if (isset($counts[(string) $row['relation']])) {
            $counts[(string) $row['relation']] = (int) $row['n'];
        }
    }
    $total = $repo->crmContactCount($tenant);
    $classified = array_sum($counts);
    $counts['okänd'] += max(0, $total - $classified);
    $counts['alla'] = $total;

    return $counts;
}

/** DATETIME-format (MySQL kräver det), samma som jämförelseparametrarna. */
function crm_now(): string
{
    return flow_clock_now()->format('Y-m-d H:i:s');
}

/** Duplicate key (PK): en parallell skrivning hann före. Allt annat kastas vidare. */
function crm_is_duplicate_key(PDOException $e): bool
{
    return (string) $e->getCode() === '23000' || (string) ($e->errorInfo[0] ?? '') === '23000';
}

/** Sparar alltid (även över auto), confidence 100. Kontakten måste finnas hos tenanten; annars false. */
function crm_relation_set_manual(PDO $pdo, int $tenant, string $contactId, string $relation, string $by): bool
{
    if (!crm_relation_valid($relation) || !crm_contact_exists($pdo, $tenant, $contactId)) {
        return false;
    }
    $now = crm_now();
    $reason = 'Ändrad manuellt'; // ingen persondata i skälet; användaren står i set_by
    $by = mb_substr($by, 0, 64);
    $upd = static function () use ($pdo, $tenant, $contactId, $relation, $reason, $by, $now): void {
        $pdo->prepare('UPDATE contact_relation SET relation = ?, source = \'manuell\', confidence = 100, reason = ?, step = \'\', set_by = ?, updated_at = ? WHERE tenant_id = ? AND contact_id = ?')
            ->execute([$relation, $reason, $by, $now, $tenant, $contactId]);
    };
    if (crm_relation_get($pdo, $tenant, $contactId) !== null) {
        $upd(); // rowCount() är 0 på MySQL när inget ändras (dubbelklick): förlita dig aldrig på den

        return true;
    }
    try {
        $pdo->prepare('INSERT INTO contact_relation (tenant_id, contact_id, relation, source, confidence, reason, step, set_by, created_at, updated_at) VALUES (?, ?, ?, \'manuell\', 100, ?, \'\', ?, ?, ?)')
            ->execute([$tenant, $contactId, $relation, $reason, $by, $now, $now]);
    } catch (PDOException $e) {
        if (!crm_is_duplicate_key($e) || crm_relation_get($pdo, $tenant, $contactId) === null) {
            throw $e; // 23000 utan rad = NOT NULL/annan constraint, ingen riktig dubblett
        }
        $upd(); // en auto-rad hann in: manuell vinner
    }

    return true;
}

/**
 * Automatisk klassning. Skriver bara när raden saknas eller är auto; en manuell rad rörs aldrig. @return bool true om en rad skrevs
 */
function crm_relation_set_auto(PDO $pdo, int $tenant, string $contactId, string $relation, int $confidence, string $reason, string $step): bool
{
    if (!crm_relation_valid($relation) || !in_array($step, ['regel', 'inkorg', 'grok'], true) || !crm_contact_exists($pdo, $tenant, $contactId)) {
        return false;
    }
    $now = crm_now();
    $confidence = max(0, min(100, $confidence));
    $reason = mb_substr($reason, 0, 191);
    $existing = crm_relation_get($pdo, $tenant, $contactId);
    if ($existing !== null) {
        if ($existing['source'] !== 'auto') {
            return false; // manuell rad
        }
        $pdo->prepare('UPDATE contact_relation SET relation = ?, confidence = ?, reason = ?, step = ?, updated_at = ? WHERE tenant_id = ? AND contact_id = ? AND source = \'auto\'')
            ->execute([$relation, $confidence, $reason, $step, $now, $tenant, $contactId]);

        return true;
    }
    try {
        $pdo->prepare('INSERT INTO contact_relation (tenant_id, contact_id, relation, source, confidence, reason, step, set_by, created_at, updated_at) VALUES (?, ?, ?, \'auto\', ?, ?, ?, \'\', ?, ?)')
            ->execute([$tenant, $contactId, $relation, $confidence, $reason, $step, $now, $now]);
    } catch (PDOException $e) {
        if (!crm_is_duplicate_key($e) || crm_relation_get($pdo, $tenant, $contactId) === null) {
            throw $e;
        }

        return false; // parallell körning hann före (PK)
    }

    return true;
}

function crm_contact_exists(PDO $pdo, int $tenant, string $contactId): bool
{
    return crm_contacts($pdo)->crmContactExists($tenant, $contactId);
}

/**
 * Att göra: kontakter skapade inom $days dagar som jobbet klassat som okänd (bara rader jobbet skrivit). Filtrerar på kontaktens created_at, inte på radens.
 *
 * @return list<array{contact_id: string, name: string, created_at: string}>
 */
function crm_unclassified_recent(PDO $pdo, int $tenant, int $days, int $limit): array
{
    $limit = max(1, min(100, $limit));
    $since = flow_clock_now()->modify('-' . max(1, $days) . ' days')->format('Y-m-d H:i:s');
    $out = [];
    foreach (crm_contacts($pdo)->crmUnclassifiedRecent($tenant, $since, $limit) as $row) {
        $json = json_decode((string) $row['row_json'], true);
        $name = is_array($json) && function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($json) : '';
        $out[] = ['contact_id' => (string) $row['contact_id'], 'name' => $name !== '' ? $name : (string) $row['fold'], 'created_at' => (string) $row['created_at']];
    }

    return $out;
}

function crm_unclassified_recent_count(PDO $pdo, int $tenant, int $days): int
{
    $since = flow_clock_now()->modify('-' . max(1, $days) . ' days')->format('Y-m-d H:i:s');
    return crm_contacts($pdo)->crmUnclassifiedRecentCount($tenant, $since);
}

/** Kontakten med sin relation för detaljpanelen; null om kontakten inte finns hos tenanten. */
function crm_relation_detail(PDO $pdo, int $tenant, string $contactId): ?array
{
    $row = crm_contacts($pdo)->crmDetail($tenant, $contactId);
    if (!is_array($row)) {
        return null;
    }
    $json = json_decode((string) $row['row_json'], true);
    $name = is_array($json) && function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($json) : '';

    return [
        'contact_id' => (string) $row['contact_id'],
        'name' => $name !== '' ? $name : (string) $row['fold'],
        'relation' => (string) ($row['relation'] ?? 'okänd'),
        'source' => (string) ($row['source'] ?? ''),
        'confidence' => (int) ($row['confidence'] ?? 0),
        'reason' => (string) ($row['reason'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

/**
 * Relation per kontakt-id i en fråga (högst 300 id, chunkade (listan är högst 250 rader plus den öppna kontakten)). Saknad rad ger okänd/''/0.
 *
 * @param list<string> $ids
 * @return array<string, array{relation: string, source: string, confidence: int}>
 */
function crm_relation_map(PDO $pdo, int $tenant, array $ids): array
{
    $ids = array_slice(array_values(array_unique(array_map('strval', $ids))), 0, 300);
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = ['relation' => 'okänd', 'source' => '', 'confidence' => 0];
    }
    foreach (array_chunk($ids, 200) as $chunk) {
        $place = implode(',', array_fill(0, count($chunk), '?'));
        $sql = 'SELECT contact_id, relation, source, confidence FROM contact_relation WHERE tenant_id = ? AND contact_id IN (' . $place . ') LIMIT 250'; // bara ?-platshållare i $place
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$tenant], $chunk));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['contact_id']] = ['relation' => (string) $row['relation'], 'source' => (string) $row['source'], 'confidence' => (int) $row['confidence']];
        }
    }

    return $out;
}
