<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/dashboard_oversikt.php';
require_once __DIR__ . '/flowstack_floden.php';

/** Tom-vy i ett kort: förklarar vad appen är till för. */
function dashboard_oversikt_empty(string $text): string
{
    return '<span class="mk-empty">' . e($text) . '</span>';
}

/** Stor siffra med etikett. */
function dashboard_oversikt_big(int|string $n, string $label): string
{
    return '<span class="dash-big">' . e((string) $n) . '</span><span class="dash-big-l">' . e($label) . '</span>';
}

/** Ruta «Börja här». @param array<string,mixed> $data */
function dashboard_oversikt_start_html(array $data): string
{
    $items = (array) ($data['start'] ?? []);
    $total = (int) ($data['total'] ?? 0);
    $more = !empty($data['more']);
    $btn = '<a class="mk-primary" href="' . e(flow_tab_url('attgora')) . '">Öppna Att göra</a>';
    if ($items === []) {
        return '<div class="mk-start"><div class="mk-start-l"><div class="mk-kick">Börja här</div><h2 class="mk-h2">Inget väntar på dig idag</h2>'
            . '<p class="mk-text">Här visas dagens viktigaste saker: ärenden som väntar på svar och påminnelser som ska göras.</p></div>' . $btn . '</div>';
    }
    $li = '';
    foreach ($items as $it) {
        $src = (string) ($it['src'] ?? '');
        $li .= '<li><span class="att-src att-src-' . e($src) . '">' . e((string) ($it['src_label'] ?? '')) . '</span> ' . e((string) ($it['title'] ?? ''))
            . ' <em>' . e((string) ($it['when'] ?? '')) . '</em></li>';
    }
    $head = $more ? 'Minst ' . $total . ' saker väntar på dig' : ($total === 1 ? '1 sak väntar på dig' : $total . ' saker väntar på dig');
    $foot = '<p class="mk-text">Samma lista och samma ordning som i Att göra. <a href="' . e(flow_tab_url('attgora')) . '">Visa alla ' . $total . ' i Att göra</a></p>';

    return '<div class="mk-start"><div class="mk-start-l"><div class="mk-kick">Börja här</div><h2 class="mk-h2">'
        . e($head) . '</h2><ul class="mk-list">' . $li . '</ul>' . $foot . '</div>' . $btn . '</div>';
}

/** Raden med förslag. Bara länkar (GET): ingenting skickas eller ändras utan att användaren själv klickar och bekräftar. */
function dashboard_oversikt_ai_html(array $data): string
{
    $sug = dashboard_oversikt_suggestions($data);
    $h = '<div class="mk-ai"><div class="mk-ai-h">✦ Flowstack har förberett åt dig</div>';
    if ($sug === []) {
        return $h . '<p class="mk-text">Här dyker förslag upp när Flowstack ser något du kan ha nytta av, till exempel ett utkast eller en bokning. Inget skickas utan att du klickar.</p></div>';
    }
    foreach ($sug as $s) {
        $h .= '<div class="mk-ai-r"><span>' . e($s['text']) . '</span><a href="' . e($s['href']) . '">' . e($s['label']) . '</a></div>';
    }

    return $h . '</div>';
}

/** Statuskorten i menyordning. @param array<string,mixed> $data */
function dashboard_oversikt_cards_html(array $data): string
{
    $on = (array) ($data['on'] ?? []);
    $st = (array) ($data['stats'] ?? []);
    $c = '';
    if (!empty($on['inkorg'])) {
        $s = $st['inkorg'] ?? null;
        $c .= dashboard_card('inkorg', 'Inkorg', flow_tab_url('inkorg'),
            $s === null || $s['open'] === 0 ? dashboard_oversikt_empty('Här kommer dina mejl och ärenden. Allt som väntar på svar samlas här.') : dashboard_oversikt_big($s['open'], $s['open'] === 1 ? 'öppet ärende' : 'öppna ärenden'),
            $s === null || $s['open'] === 0 ? [] : [dashboard_n($s['mine'], 'är ditt', 'är dina')], flow_nav_icon('inkorg', true));
    }
    if (!empty($on['bookings'])) {
        $s = $st['bookings'] ?? null;
        $empty = $s === null || ($s['week0'] + $s['week1'] + $s['week2']) === 0;
        $c .= dashboard_card('bookings', 'Kalender', flow_tab_url('bookings'),
            $empty ? dashboard_oversikt_empty('Här ser du dina bokningar vecka för vecka. Inga bokningar de närmaste tre veckorna.') : dashboard_columns([['Denna vecka', $s['week0']], ['Nästa vecka', $s['week1']], ['Veckan därpå', $s['week2']]]),
            [], flow_nav_icon('bookings', true));
    }
    $k = isset($data['contacts']) ? (int) $data['contacts'] : null;
    $c .= dashboard_card('kontakter', 'Kontakter', flow_tab_url('kontakter'),
        $k === null || $k === 0 ? dashboard_oversikt_empty('Här samlas dina kunder. De kommer in från mejlen eller när du lägger till dem.') : dashboard_oversikt_big((int) $k, $k === 1 ? 'kontakt' : 'kontakter'),
        [], flow_nav_icon('kontakter', true));
    if (!empty($on['reminders'])) {
        $s = $st['reminders'] ?? null;
        $sign = (int) ($st['fullmakter']['outstanding'] ?? 0);
        $lines = [];
        if ($s !== null && $s['ongoing'] > 0) {
            $lines = [dashboard_n($s['today'], 'ska ringas idag', 'ska ringas idag'), '<span class="dash-tone-late">' . dashboard_n($s['late'], 'är försenad', 'är försenade') . '</span>'];
        }
        if ($sign > 0) {
            $lines[] = dashboard_n($sign, 'offert väntar på signering', 'offerter väntar på signering');
        }
        $c .= dashboard_card('reminders', flow_reminders_app_name(), flow_tab_url('reminders'),
            $s === null || $s['ongoing'] === 0 ? dashboard_oversikt_empty('Här följer du dina affärer och vem som ska ringas. Inga pågående just nu.')
                : dashboard_oversikt_big($s['ongoing'], 'pågående') . dashboard_bar([[$s['late'], 'late'], [$s['today'], 'ice'], [max(0, $s['ongoing'] - $s['late'] - $s['today']), 'rest']]),
            $lines, flow_nav_icon('reminders', true));
    }
    if (!empty($on['inkorg']) || !empty($on['reminders'])) {
        $late = (int) ($data['late'] ?? 0);
        $today = (int) ($data['today'] ?? 0);
        $c .= dashboard_card('attgora', 'Att göra', flow_tab_url('attgora'),
            $late + $today === 0 ? dashboard_oversikt_empty('Här samlas dagens uppgifter. Just nu är allt gjort.') : dashboard_oversikt_big(dashboard_oversikt_count_label($late + $today, !empty($data['more'])), 'Idag och försenat') . dashboard_bar([[$late, 'late'], [$today, 'ice']]),
            $late + $today === 0 ? [] : ['<span class="dash-tone-late">' . dashboard_n($late, 'är försenad', 'är försenade') . '</span>', dashboard_n($today, 'ska göras idag', 'ska göras idag')],
            flow_nav_icon('attgora', true));
    }
    // Kund med kärnmeny når inte ordersidan härifrån: inga ordersiffror.
    $o = !empty($on['ordrar']) && !(function_exists('flow_nav_core_menu') && flow_nav_core_menu()) ? ($st['ordrar'] ?? null) : null;
    $c .= dashboard_card('flode', 'Flowstack', flow_flode_home_href(),
        $o === null || $o['total'] === 0 ? dashboard_oversikt_empty('Här byggs flöden som passar just ditt företag, till exempel hur en order går från förfrågan till faktura.') : dashboard_oversikt_big($o['total'], 'ordrar i arbete'),
        $o === null || $o['total'] === 0 || $o['unbilled'] === 0 ? [] : ['<span class="dash-tone-warn">' . dashboard_n($o['unbilled'], 'har fastnat i ett steg', 'har fastnat i ett steg') . '</span>'],
        flow_nav_icon('flode', true));

    return '<div class="dash-grid mk-grid3">' . $c . '</div>';
}

/** Raden «Anslutningar». Röd eller gul bara när något är trasigt. @param array<string,mixed> $data */
function dashboard_oversikt_conn_html(array $data): string
{
    $conn = $data['conn'] ?? null;
    $parts = '';
    if (is_array($conn)) {
        foreach ([['mail', 'Mejl', 'konto', 'konton'], ['cal', 'Kalender', 'kalender', 'kalendrar']] as [$k, $label, $one, $many]) {
            $n = (int) $conn[$k]['n'];
            if ($n === 0) {
                continue;
            }
            $bad = (int) $conn[$k]['bad'];
            $parts .= $bad > 0
                ? '<span class="mk-warn">● ' . e($label) . ': ' . $bad . ' behöver kopplas om</span>'
                : '<span class="mk-ok">● ' . e($label) . ': ' . $n . ' ' . e($n === 1 ? $one : $many) . '</span>';
        }
    }

    if ($parts === '') {
        return '';
    }

    return '<div class="mk-conn"><span class="mk-kick">Anslutningar</span>' . $parts . '</div>';
}

/** @param array<string,mixed> $data från dashboard_oversikt_collect (ingen DB här) */
function dashboard_oversikt_html(array $data): string
{
    return '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/oversikt/oversikt.css')) . '">'
        . '<section class="dash mk-page"><h1 class="dash-h1">Översikt</h1><p class="att-lead">Så ligger det till just nu. Börja längst upp.</p>'
        . dashboard_oversikt_start_html($data) . dashboard_oversikt_ai_html($data) . dashboard_oversikt_cards_html($data) . dashboard_oversikt_conn_html($data) . '</section>';
}
