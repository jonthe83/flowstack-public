<?php

declare(strict_types=1);

/**
 * Relationsfilter och relationssortering för Kontakter-listan (kund ≠ 1). Rena hjälpfunktioner.
 * Kund 1 (flow) ignorerar både rel och sort, så listan där är oförändrad.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmRelations.php';

/** Giltig relation ur ?rel=, annars ''. Alltid '' för kund 1. */
function crm_list_relation_param(array $query, int $tenant): string
{
    $rel = $query['rel'] ?? '';

    return $tenant !== 1 && is_string($rel) && crm_relation_valid($rel) ? $rel : '';
}

/** 'relation', 'namn' eller 'adress'. Kund ≥ 2 sorterar på namn som standard; kund 1 alltid adress. */
function crm_list_sort_param(array $query, int $tenant): string
{
    if ($tenant === 1) {
        return 'adress';
    }
    $sort = (string) ($query['sort'] ?? '');
    if ($sort === 'relation') {
        return 'relation';
    }
    if ($sort === 'adress') {
        return 'adress';
    }
    return 'namn';
}

/**
 * Where-fragment mot contacts (okvalificerad tabell i selectPage/countWhere). 'okänd' tar även kontakter utan rad (NOT IN mot rader som har en annan relation).
 *
 * @return array{sql: string, args: list<mixed>}
 */
function crm_list_where(string $relation, int $tenant): array
{
    if (!crm_relation_valid($relation)) {
        return ['sql' => '', 'args' => []];
    }
    // Okvalificerat id: de frågor som läser contacts (selectPage, countWhere) har bara den tabellen i FROM.
    $base = 'SELECT r.contact_id FROM contact_relation r WHERE r.tenant_id = ? AND r.relation ';
    if ($relation === 'okänd') {
        return ['sql' => ' AND id NOT IN (' . $base . '<> ?)', 'args' => [$tenant, 'okänd']];
    }

    return ['sql' => ' AND id IN (' . $base . '= ?)', 'args' => [$tenant, $relation]];
}

/**
 * Relationsordning för PHP-listan (reservvägen): kund först, okänd sist.
 *
 * @param array<string, array<string, mixed>> $rows
 * @param array<string, array{relation: string}> $map
 * @return array<string, array<string, mixed>>
 */
function crm_list_group_rows(array $rows, array $map): array
{
    $rank = array_flip(array_keys(CRM_RELATIONS));
    $pos = array_flip(array_map('strval', array_keys($rows)));
    uksort($rows, static function ($a, $b) use ($rank, $map, $pos): int {
        $ra = $rank[$map[(string) $a]['relation'] ?? 'okänd'] ?? 99;
        $rb = $rank[$map[(string) $b]['relation'] ?? 'okänd'] ?? 99;

        return $ra <=> $rb ?: $pos[(string) $a] <=> $pos[(string) $b];
    });

    return $rows;
}
