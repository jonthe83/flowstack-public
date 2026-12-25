<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: kontaktuppgifter till knapparna Svara, Boka och Ring. Ett svep för alla rader (en tenant-scopad fråga, inget N+1),
 * bara id som redan finns i listan (aldrig id från requesten). Kontakt i annat bolag än användarens ger ingen knapp.
 * Item.contact = {id, name, phone, company}. E-post läggs aldrig i HTML. Inget skickas: knapparna är länkar (GET skriver inget).
 */

/**
 * @param list<string> $ids
 * @return array<string, array{id:string,name:string,phone:string,company:string}>
 */
function dashboard_attgora_contacts(PDO $pdo, array $ids): array
{
    $ids = array_slice(array_values(array_unique(array_filter($ids, static fn ($v): bool => is_string($v) && $v !== '' && strlen($v) <= 100))), 0, 500);
    if ($ids === [] || !function_exists('flow_contacts_repo') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return [];
    }
    $out = [];
    foreach (flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $found) {
        $row = json_decode((string) ($found['row_json'] ?? ''), true);
        if (!is_array($row) || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($row['company'] ?? null))) {
            continue;
        }
        $row['id'] = (string) $found['id'];
        $view = flow_contacts_sole_view_from_contact($row);
        $out[(string) $found['id']] = ['id' => (string) $found['id'], 'name' => trim((string) ($view['name'] ?? '')), 'phone' => trim((string) ($view['phone'] ?? '')), 'company' => trim((string) ($row['company'] ?? ''))];
    }

    return $out;
}

/** Lägger item.contact på alla rader vars contact_id hittades (en fråga totalt). */
function dashboard_attgora_attach_contacts(array $groups, ?PDO $pdo): array
{
    if (!$pdo instanceof PDO) {
        return $groups;
    }
    $ids = [];
    foreach ($groups as $list) {
        foreach ($list as $item) {
            $ids[] = (string) ($item['contact_id'] ?? '');
        }
    }
    try {
        $found = dashboard_attgora_contacts($pdo, $ids);
    } catch (Throwable) {
        return $groups;
    }
    foreach ($groups as $g => $list) {
        foreach ($list as $i => $item) {
            $c = $found[(string) ($item['contact_id'] ?? '')] ?? null;
            if ($c !== null) {
                $groups[$g][$i]['contact'] = $c;
            }
        }
    }

    return $groups;
}

/** tel:-länk ur ett telefonnummer; blockerar aldrig på format. '' utan nummer. */
function dashboard_attgora_tel_href(string $phone): string
{
    $digits = preg_replace('/[^\d+]/', '', $phone) ?? '';

    return $digits === '' ? '' : 'tel:' . $digits;
}

/**
 * Länkarna Svara, Boka, Ring för en rad: [['label' => 'Svara', 'href' => ...], ...]. Svara på Inkorgsrad = ärendet (även utan kontakt).
 *
 * @param array<string,mixed> $item
 * @return list<array{label:string,href:string}>
 */
function dashboard_attgora_contact_links(array $item): array
{
    static $newcase = []; // flow_inkorg_newcase_url läser config: en gång per bolag
    $c = is_array($item['contact'] ?? null) ? $item['contact'] : null;
    $links = [];
    $reply = '';
    if (($item['src'] ?? '') === 'inkorg') {
        foreach ((array) ($item['actions'] ?? []) as $a) {
            if (($a['kind'] ?? '') === 'link') {
                $reply = (string) ($a['href'] ?? '');
            }
        }
    } elseif ($c !== null && (!function_exists('flow_app_module_on') || flow_app_module_on('inkorg'))) {
        require_once __DIR__ . '/inkorg.php'; // Inkorgens funktioner laddas lat (som dashboard_attgora_post_thread)
        $co = (string) $c['company'];
        $newcase[$co] ??= flow_inkorg_newcase_url('__CID__', $co); // mall per bolag, id sätts per rad
        $reply = str_replace('__CID__', rawurlencode((string) $c['id']), $newcase[$co]);
    }
    if ($reply !== '') {
        $links[] = ['label' => 'Svara', 'href' => $reply];
    }
    if ($c !== null) {
        if (!function_exists('flow_app_module_on') || flow_app_module_on('bookings')) {
            $links[] = ['label' => 'Boka', 'href' => flow_bookings_url(['kontakt' => $c['id']])];
        }
        $tel = dashboard_attgora_tel_href((string) $c['phone']);
        if ($tel !== '') {
            $links[] = ['label' => 'Ring', 'href' => $tel];
        }
    }

    return $links;
}
