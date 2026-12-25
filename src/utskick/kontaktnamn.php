<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/contacts/ContactRepository.php';
require_once dirname(__DIR__) . '/kontakter/rad_kanal.php';

/**
 * Kontakternas visningsnamn ('' när namn saknas) och om användaren får se dem, samma bolagsspärr som flow_kontakt_get.
 * Kontakter som inte finns hos kunden saknas i svaret.
 *
 * @param list<string> $ids
 * @return array<string,array{name:string,allowed:bool}>
 */
function flow_contacts_row_names(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique($ids));
    if ($ids === []) {
        return [];
    }
    $out = [];
    foreach (flow_contacts_repo($pdo)->selectSoleIds($ids, false) as $row) {
        $json = json_decode((string) $row['row_json'], true);
        $json = is_array($json) ? $json : [];
        $out[(string) $row['id']] = [
            'name' => $json === [] ? '' : flow_kontakt_row_name($json),
            'allowed' => flow_record_company_allowed($json['company'] ?? null),
        ];
    }

    return $out;
}

/** Orterna som kundens kontakter har, som de är sparade (sort_city: gemener, med å, ä och ö kvar som egna tecken). Repositoryt binder till aktuell kund. @return list<string> */
function flow_contacts_audience_cities(PDO $pdo): array
{
    return array_map('strval', flow_contacts_repo($pdo)->selectColumn('contacts', 'sort_city', "sort_city <> ''", [], 'GROUP BY sort_city'));
}
