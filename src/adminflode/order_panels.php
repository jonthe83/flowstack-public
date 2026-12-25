<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/ordrar_parts.php';

/**
 * Kundens val för panel-svaret: delen 'order_panels' (se af_ordrar_part_names()). Saknas delen eller namnet
 * gäller kärnans standard.
 *
 * @return array<string, mixed>
 */
function af_order_panels_part(): array
{
    $part = af_ordrar_part('order_panels', []);

    return is_array($part) ? $part : [];
}

/** Sant när kunden vill ha uppslagsrutan 'lm' i svaret (bara bool true räknas). Standard: falskt. */
function af_order_panels_include_lm(): bool
{
    return (af_order_panels_part()['include_lm'] ?? false) === true;
}

/**
 * Filtret som körs på varje kort, head och menu. Kundens Closure ur delen 'order_panels' vinner; annars kärnans
 * af_hide_etapp1_html (standard: döljer etapp 1-delar).
 */
function af_order_panels_html_filter(string $html): string
{
    $filter = af_order_panels_part()['html_filter'] ?? null;

    return $filter instanceof \Closure ? $filter($html) : af_hide_etapp1_html($html);
}

/**
 * Ordersidan: uppdaterad HTML för de rutor som visar orderdata, så sidan kan byta dem
 * direkt efter en ändring (flowOrderChanged i assets/js/ordrar-v3.js) utan omladdning.
 *
 * Ren läsning. Ordern läses med samma kontroll som sidan (af_ordrar_visible_get: bolag och
 * behörighet) och ritas med samma kod som sidan (af_ordrar_v3_html). En order som inte är
 * synlig för den inloggade ger tomt svar. Filen heter inte ordrar*.php, så golden-testet
 * för de flyttade ordersfilerna är orört.
 *
 * Svaret: ['cards' => [steg => html], 'head' => html, 'menu' => html]. Tomt när ordern inte syns.
 *
 * @return array{cards: array<string, string>, head: string, menu: string}|array{}
 */
function af_order_panels(int $orderId): array
{
    if ($orderId <= 0 || af_ordrar_sibling('ordrar_visible_get') === null || af_ordrar_sibling('ordrar_v3_html') === null) {
        return [];
    }
    $row = af_ordrar_sibling_call('ordrar_visible_get', $orderId);
    if (!is_array($row) || !af_ordrar_sibling_call('ordrar_v3_supports', $row)) {
        return [];
    }
    if (function_exists('flow_contacts_sole_paint_order')) {
        $row = flow_contacts_sole_paint_order($row);
    }
    $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
    // Ren läsning: inga externa anrop (Fortnox m.fl.) och därmed inga skrivningar till ordern under ritningen. Läget återställs efteråt.
    $wasLive = af_ordrar_sibling_call('ordrar_external_live');
    af_ordrar_sibling_call('ordrar_external_live', false);
    try {
        $reminder = af_ordrar_sibling_call('ordrar_reminder_for_row', $row, $orderId);
        // Samma identitet som sidans GET, men inget sparas (allowLookup=false, save=false).
        $open = af_ordrar_sibling_call('ordrar_prepare_open_identity', $row, is_array($reminder) ? $reminder : null, false, false);
        $html = af_ordrar_sibling_call('ordrar_v3_html', $open, $company, $orderId, af_ordrar_sibling_call('ordrar_resolve_store'), null, null, is_array($reminder) ? $reminder : null);
    } finally {
        af_ordrar_sibling_call('ordrar_external_live', $wasLive);
    }

    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $xp = new DOMXPath($doc);
    $inner = static function (?DOMNode $node) use ($doc): string {
        $out = '';
        if ($node !== null) {
            foreach ($node->childNodes as $child) {
                $out .= $doc->saveHTML($child);
            }
        }

        return $out;
    };
    $cards = [];
    foreach ($xp->query('//div[@id="v3-main"]/section[contains(concat(" ", normalize-space(@class), " "), " v3-card ")][@data-step]') ?: [] as $card) {
        if ($card instanceof DOMElement) {
            $cards[$card->getAttribute('data-step')] = $doc->saveHTML($card);
        }
    }
    if ($cards === []) {
        return [];
    }
    $head = $xp->query('//*[@id="v3-ohead"]')->item(0);
    $menu = $xp->query('//*[@id="v3-menu"]')->item(0);

    $result = [];
    if (af_order_panels_include_lm()) {
        // Rutan «Hämtas…»/uppslagsfel ligger i #v3-main men utanför korten: klienten byter eller tar bort den (annars står «Hämtas…» kvar).
        $lm = $xp->query('//div[@id="v3-main"]/div[@data-v3-lm]')->item(0);
        $result['lm'] = $lm instanceof DOMElement ? $doc->saveHTML($lm) : '';
    }
    $result['cards'] = array_filter(array_map(static fn (string $h): string => af_order_panels_html_filter($h), $cards), static fn (string $h): bool => $h !== '');
    $result['head'] = af_order_panels_html_filter($head instanceof DOMElement ? $inner($head) : '');
    $result['menu'] = af_order_panels_html_filter($menu instanceof DOMElement ? $inner($menu) : '');

    return $result;
}
