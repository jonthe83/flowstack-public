<?php

declare(strict_types=1);

/**
 * Kontakter, CSV-export av det som visas: samma sökning, filter och sortering som listan.
 * Lagret är redan bundet till tenant, så ingen egen tenantfiltrering behövs (testet bevisar det).
 * Personnummer finns inte med i någon kolumn.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/csv_fil.php';

const FLOW_KONTAKTER_CSV_EXPORT_MAX = 20000; // shortcut: taket, höjs om någon har fler

/** Kolumner i export och mall, i ordning. Företag finns inte: kontakten har inget kundföretagsfält (bolag/office är något annat). */
function flow_kontakter_csv_columns(): array
{
    return ['Namn', 'E-post', 'Telefon', 'Adress', 'Postnummer', 'Ort', 'Kommentar'];
}

/** @param list<string> $cells */
function flow_kontakter_csv_line(array $cells): string
{
    $fh = fopen('php://temp', 'r+');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, $cells, ';', '"', '', "\r\n");
    rewind($fh);
    $line = (string) stream_get_contents($fh);
    fclose($fh);

    return $line;
}

/** Mallen: rubrikrad och en uppenbart påhittad rad. Ingen kunddata. */
function flow_kontakter_csv_template_string(): string
{
    return "\xEF\xBB\xBF" . flow_kontakter_csv_line(flow_kontakter_csv_columns())
        . flow_kontakter_csv_line(['Anna Exempel', 'anna@exempel.example', '+46701740605', 'Exempelvägen 1', '12345', 'Exempelstad', '']);
}

/**
 * Bygger exporten ur samma frågeparametrar som listan (q, f, rel, sort, kf/ko/kv/kj). Kontor/bolag ur sessionen.
 *
 * @param array<string, mixed> $src
 * @return array{csv:string,count:int,total:int,truncated:bool}
 */
function flow_kontakter_csv_build(?FlowStore $store, array $src): array
{
    require_once dirname(__DIR__) . '/crm/CrmList.php';
    $tenant = flow_tenant_param();
    $q = trim((string) ($src['q'] ?? ''));
    $f = (string) ($src['f'] ?? 'alla');
    $office = flow_contacts_domain_office()['office'];
    $view = flow_kontakter_view(
        $store,
        $q,
        $f,
        $office,
        FLOW_KONTAKTER_CSV_EXPORT_MAX,
        '',
        crm_list_relation_param($src, $tenant),
        crm_list_sort_param($src, $tenant),
        flow_contacts_filter_input($src)
    );
    $out = "\xEF\xBB\xBF" . flow_kontakter_csv_line(flow_kontakter_csv_columns());
    $count = 0;
    foreach ($view['rows'] as $row) {
        if (!is_array($row) || $count >= FLOW_KONTAKTER_CSV_EXPORT_MAX) {
            continue;
        }
        $owners = flow_contacts_domain_owners($row);
        $cells = [
            (string) ($owners['owner1']['name'] ?? ''),
            flow_kontakt_row_email($row),
            flow_kontakt_row_phone($row),
            (string) ($row['street'] ?? ''),
            (string) ($row['postal_code'] ?? ''),
            (string) ($row['city'] ?? ''),
            flow_kontakt_ovrigt($row),
        ];
        $out .= flow_kontakter_csv_line(array_map(static fn (string $v): string => flow_kontakter_csv_shield(trim($v)), $cells));
        $count++;
    }

    return ['csv' => $out, 'count' => $count, 'total' => (int) ($view['total'] ?? $count), 'truncated' => (int) ($view['total'] ?? 0) > $count];
}

/** POST med CSRF (index.php). Strömmar filen och avslutar. Samma inloggningskontroll som kontakter.save. */
function flow_kontakter_csv_export(?FlowStore $store, array $post): never
{
    require_once dirname(__DIR__) . '/contacts/ContactsApi.php';
    flow_contacts_api_authorize();
    $built = flow_kontakter_csv_build($store, $post);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="kontakter-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $built['csv'];
    exit;
}
