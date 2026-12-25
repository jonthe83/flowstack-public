<?php

declare(strict_types=1);

/**
 * Relationsväljaren på kontaktkortet (kund ≠ 1): chip + panel med källa, skäl och ÄNDRA TILL (POST crm.set_relation).
 * Bara läsning via CrmStore; ingen klassning på sidladdning. Allt utskrivet escapas med e().
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmStore.php';
require_once dirname(__DIR__) . '/kontakter/rad_kanal.php';

/**
 * Relationsväljare på kontaktkortet: <details> (fungerar utan JS och överlever att kortet byts via fetch).
 * En PK-fråga, eller ingen om anroparen skickar in redan läst rad ($detail från crm_relation_detail). Tom sträng för kund 1.
 *
 * @param array<string, mixed>|null $detail
 */
function crm_card_chip_html(PDO $pdo, int $tenant, string $contactId, ?array $detail = null): string
{
    if ($tenant === 1 || $contactId === '') {
        return '';
    }
    try {
        $row = $detail ?? crm_relation_detail($pdo, $tenant, $contactId);
    } catch (Throwable) {
        return ''; // tabellen finns inte än (före migreringen): kontaktkortet får aldrig falla på en etikett
    }
    if ($row === null) {
        return ''; // kontakten finns inte i den här tenanten
    }
    $rel = (string) ($row['relation'] ?? 'okänd');
    $label = crm_relation_label($rel);
    $e = e($rel);
    $out = '<details class="kt-rel-pick" data-rel="' . $e . '"><summary class="crmrel-chip kt-rel-chip" data-rel="' . $e . '">' . e($label)
        . '<svg class="kt-rel-chev" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>'
        . '<div class="kt-rel-panel" id="kt-rel-panel"><div class="kt-rel-now"><span class="crmrel-rel" data-rel="' . $e . '">' . e($label) . '</span><b>'
        . e(crm_view_source_text((string) ($row['source'] ?? ''), (int) ($row['confidence'] ?? 0))) . '</b></div>';
    $reason = (string) ($row['reason'] ?? '');
    if ($reason !== '' && !(($row['source'] ?? '') === 'manuell' && $reason === crm_view_source_text('manuell', 100))) {
        $out .= '<div class="crmrel-why"><ul><li>' . e($reason) . '</li></ul></div>';
    }
    $out .= '<div class="crmrel-set"><span class="crmrel-kick">Ändra till</span>';
    foreach (CRM_RELATIONS as $key => $l) {
        if ($key === $rel) {
            continue;
        }
        $out .= '<form method="post" action="' . e(flow_url('index.php?p=kontakter')) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="crm.set_relation">'
            . '<input type="hidden" name="id" value="' . e($contactId) . '">'
            . '<input type="hidden" name="relation" value="' . e($key) . '">'
            . '<button type="submit" class="crmrel-set-btn">' . e($l) . '</button></form>';
    }

    return $out . '</div><p class="kt-rel-note">' . e(flow_copy('En manuell ändring vinner över all framtida automatik.', 'Det du väljer själv gäller alltid före det som sätts automatiskt.')) . '</p></div></details>';
}

/** Radens källa i klartext: manuell, auto med säkerhet, eller ej klassad än. */
function crm_view_source_text(string $source, int $confidence): string
{
    if ($source === 'manuell') {
        return 'Ändrad manuellt';
    }
    if ($source === 'auto') {
        return 'Klassad automatiskt · säkerhet ' . $confidence . ' %';
    }

    return 'Ej klassad än';
}
