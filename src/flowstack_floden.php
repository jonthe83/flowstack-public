<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Kundens flöden (krok pages: nav = flode och flode_namn satt), i krokens ordning. Tom lista när inget finns. */
function flow_flode_flows(): array
{
    $pages = function_exists('flow_ext') ? flow_ext('pages') : null;
    $out = [];
    foreach (is_array($pages) ? $pages : [] as $p => $entry) {
        if (is_array($entry) && ($entry['nav'] ?? null) === 'flode' && is_string($entry['flode_namn'] ?? null) && $entry['flode_namn'] !== '') {
            $out[] = ['p' => (string) $p, 'label' => $entry['flode_namn']];
        }
    }

    return $out;
}

/** Flowstack-postens länk: första flödet, annars kärnsidan Flöden. */
function flow_flode_home_href(): string
{
    if (!flow_nav_core_menu()) {
        return flow_tab_url('flode');
    }
    $f = flow_flode_flows();

    return flow_tab_url($f[0]['p'] ?? 'floden');
}

/** Tomtexten under flödeskortet (och på kärnsidan). */
function flow_flode_empty_html(): string
{
    return '<div class="flode-empty"><p><strong>Inga flöden än.</strong></p><p>När de första jobben finns visas de här, ett flöde per jobb.</p></div>';
}

/**
 * Flödessidans innehåll: rubrik, ledtext, kort med numrerade steg och tomtexten. Allt escapas.
 *
 * @param list<array{0:string,1:string}> $steg [rubrik, beskrivning]
 */
function flow_flode_steps_html(string $titel, string $lead, string $kortrubrik, string $kortsub, array $steg): string
{
    $h = '<div class="flode-page"><h1>' . e($titel) . '</h1><p class="flode-lead">' . e($lead) . '</p>'
        . '<section class="flode-card"><h2>' . e($kortrubrik) . '</h2><p class="flode-sub">' . e($kortsub) . '</p><ol class="flode-steps">';
    foreach (array_values($steg) as $i => [$namn, $text]) {
        $h .= '<li><span class="flode-num">' . ($i + 1) . '</span><span class="flode-st"><b>' . e($namn) . '</b><span>' . e($text) . '</span></span></li>';
    }

    return $h . '</ol></section>' . flow_flode_empty_html() . '</div>';
}

/** Kärnsidan p=floden för kund utan eget flöde. */
function flow_flode_empty_page_html(): string
{
    return '<div class="flode-page"><h1>Flöden</h1><p class="flode-lead">Här ligger arbetsflöden som vi har byggt åt just ert företag.</p>' . flow_flode_empty_html() . '</div>';
}
