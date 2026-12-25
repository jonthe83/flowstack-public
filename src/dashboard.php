<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_stats.php';

/**
 * Översikten (p=oversikt): en sida med ett kort per modul bakom loggan uppe till vänster.
 * Gäller alla kunder: en kärnfunktion kommer till alla kunder via huvudkoden, utan flagga per kund (Jonathan 28/11).
 * Bara roll styr: begränsad roll ser den inte. En kund med egen meny (kroken menu_items) får sin meny oförändrad,
 * översikten ligger bakom loggan och är inte en menypost. Kundens egna orderräkning kommer via kroken dashboard_orders. Bara läsning.
 * Att göra är en egen sida (p=attgora, kärnmenyn), inte en ersättning för översikten.
 */

/** Sant för alla kunder utom begränsad roll. */
function flow_dashboard_on(): bool
{
    return !(function_exists('flow_restricted_is_limited') && flow_restricted_is_limited());
}

function flow_dashboard_url(): string
{
    return flow_tab_url('oversikt');
}

/** Loggans länk: översikten när den är på, annars den gamla länken ($fallback) oförändrad (begränsad roll). */
function flow_dashboard_home(string $fallback): string
{
    return flow_dashboard_on() ? flow_dashboard_url() : $fallback;
}

/** Vilka moduler som visas: kundens reglage (flow_app_module_on). Ordrar bara när kunden har kroken dashboard_orders och modulen är på. @return array<string,bool> */
function dashboard_modules_on(): array
{
    $on = static fn (string $m): bool => !function_exists('flow_app_module_on') || flow_app_module_on($m);

    return [
        'inkorg' => $on('inkorg'),
        'reminders' => $on('reminders'),
        'bookings' => $on('bookings'),
        'ordrar' => function_exists('flow_ext_has') && flow_ext_has('dashboard_orders') && $on('ordrar'), // utan kundens egen orderräkning inget kort
        'fullmakter' => $on('fullmakter'),
    ];
}

/** «1 ärende», «23 ärenden». */
function dashboard_n(int $n, string $one, string $many): string
{
    return '<strong>' . $n . '</strong> ' . e($n === 1 ? $one : $many);
}

/** Ring i SVG: $part av $whole (0..1) i $tone (ice, late, warn). Siffran står i mitten. */
function dashboard_ring(int $part, int $whole, string $center, string $tone = 'ice'): string
{
    $share = $whole > 0 ? max(0.0, min(1.0, $part / $whole)) : 0.0;
    $dash = round($share * 100, 2);

    return '<svg class="dash-ring dash-' . e($tone) . '" viewBox="0 0 120 120" role="img" aria-label="' . e($center) . '">'
        . '<circle class="dash-ring-track" cx="60" cy="60" r="50" pathLength="100"/>'
        . ($dash > 0 ? '<circle class="dash-ring-fill" cx="60" cy="60" r="50" pathLength="100" stroke-dasharray="' . $dash . ' 100" transform="rotate(-90 60 60)"/>' : '')
        . '<text x="60" y="60" class="dash-ring-n" text-anchor="middle" dominant-baseline="central">' . e($center) . '</text></svg>';
}

/**
 * Staplad stapel. @param list<array{0:int,1:string}> $segments [värde, ton]
 * Segment utan värde ritas inte. Utan något värde syns bara spåret.
 */
function dashboard_bar(array $segments): string
{
    $sum = array_sum(array_map(static fn (array $s): int => max(0, $s[0]), $segments));
    $h = '<div class="dash-bar" aria-hidden="true">';
    foreach ($segments as [$v, $tone]) {
        if ($v > 0 && $sum > 0) {
            $h .= '<span class="dash-seg dash-' . e($tone) . '" style="width:' . round($v / $sum * 100, 2) . '%"></span>';
        }
    }

    return $h . '</div>';
}

/** Tre staplar (veckor). @param list<array{0:string,1:int}> $cols [etikett, värde] */
function dashboard_columns(array $cols): string
{
    $max = max(1, ...array_map(static fn (array $c): int => $c[1], $cols));
    $h = '<div class="dash-cols">';
    foreach ($cols as $i => [$label, $v]) {
        $h .= '<div class="dash-col"><span class="dash-col-n">' . $v . '</span><span class="dash-col-bar"><span class="dash-' . ($i === 0 ? 'ice' : 'ice-2') . '" style="height:' . ($v > 0 ? max(6, (int) round($v / $max * 100)) : 0) . '%"></span></span><span class="dash-col-l">' . e($label) . '</span></div>';
    }

    return $h . '</div>';
}

/** @param list<string> $lines redan escapade rader */
function dashboard_card(string $key, string $title, string $href, string $visual, array $lines, string $icon): string
{
    $li = '';
    foreach ($lines as $line) {
        $li .= '<li>' . $line . '</li>';
    }

    return '<a class="dash-card dash-card-' . e($key) . '" href="' . e($href) . '">'
        . '<span class="dash-card-head"><span class="dash-card-ico" aria-hidden="true">' . $icon . '</span><span class="dash-card-title">' . e($title) . '</span></span>'
        . '<span class="dash-visual">' . $visual . '</span>'
        . '<ul class="dash-lines">' . $li . '</ul></a>';
}

function dashboard_esign_icon(): string
{
    return '<svg class="tab-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M8.5 16.5c1.5-2 2.5-2 3 0s1.5 1.5 3-.5"/></svg>';
}

/**
 * Sidans innehåll. Kort för moduler som är av ($stats saknar nyckeln) ritas inte.
 *
 * @param array<string, array<string,int>|null> $stats
 */
function dashboard_page_html(array $stats): string
{
    $cards = '';
    if (array_key_exists('inkorg', $stats)) {
        $s = $stats['inkorg'];
        $cards .= $s === null
            ? dashboard_card('inkorg', 'Inkorg', flow_tab_url('inkorg'), dashboard_ring(0, 0, '–'), [], flow_nav_icon('inkorg'))
            : dashboard_card('inkorg', 'Inkorg', flow_tab_url('inkorg'), dashboard_ring($s['mine'], $s['open'], (string) $s['open']), [
                dashboard_n($s['open'], 'öppet ärende', 'öppna ärenden'),
                dashboard_n($s['mine'], 'är din', 'är dina'),
            ], flow_nav_icon('inkorg'));
    }
    if (array_key_exists('reminders', $stats)) {
        $s = $stats['reminders'];
        $cards .= $s === null
            ? dashboard_card('reminders', flow_reminders_app_name(), flow_tab_url('reminders'), dashboard_bar([]), [], flow_nav_icon('reminders'))
            : dashboard_card('reminders', flow_reminders_app_name(), flow_tab_url('reminders'),
                '<span class="dash-big">' . $s['ongoing'] . '</span><span class="dash-big-l">pågående</span>'
                . dashboard_bar([[$s['late'], 'late'], [$s['today'], 'ice'], [max(0, $s['ongoing'] - $s['late'] - $s['today']), 'rest']]),
                [
                    dashboard_n($s['today'], 'ska ringas idag', 'ska ringas idag'),
                    '<span class="dash-tone-late">' . dashboard_n($s['late'], 'är försenad', 'är försenade') . '</span>',
                    dashboard_n($s['mine'], 'är din', 'är dina'),
                ], flow_nav_icon('reminders'));
    }
    if (array_key_exists('bookings', $stats)) {
        $s = $stats['bookings'];
        $cards .= $s === null
            ? dashboard_card('bookings', 'Kalender', flow_tab_url('bookings'), dashboard_columns([['Denna vecka', 0], ['Nästa vecka', 0], ['Veckan därpå', 0]]), [], flow_nav_icon('bookings'))
            : dashboard_card('bookings', 'Kalender', flow_tab_url('bookings'),
                dashboard_columns([['Denna vecka', $s['week0']], ['Nästa vecka', $s['week1']], ['Veckan därpå', $s['week2']]]),
                [dashboard_n($s['ahead'], 'jobb inbokat från imorgon och framåt', 'jobb inbokade från imorgon och framåt')], flow_nav_icon('bookings'));
    }
    if (array_key_exists('ordrar', $stats)) {
        $s = $stats['ordrar'];
        $cards .= $s === null
            ? dashboard_card('ordrar', 'Ordrar', flow_tab_url('ordrar'), dashboard_bar([]), [], flow_nav_icon('ordrar'))
            : dashboard_card('ordrar', 'Ordrar', flow_tab_url('ordrar'),
                '<span class="dash-big">' . $s['total'] . '</span><span class="dash-big-l">totalt</span>'
                . dashboard_bar([[$s['first'], 'ice'], [$s['unbilled'], 'warn'], [max(0, $s['total'] - $s['first'] - $s['unbilled']), 'rest']]),
                [
                    dashboard_n($s['first'], 'i första skedet och väntar mer information', 'i första skedet och väntar mer information'),
                    '<span class="dash-tone-warn">' . dashboard_n($s['unbilled'], 'borde vara klar men verkar inte vara fakturerad', 'borde vara klara men verkar inte vara fakturerade') . '</span>',
                ], flow_nav_icon('ordrar'));
    }
    if (array_key_exists('fullmakter', $stats)) {
        $s = $stats['fullmakter'];
        $url = flow_url('index.php?p=fullmakter');
        $cards .= $s === null
            ? dashboard_card('fullmakter', 'E-signering', $url, dashboard_ring(0, 0, '–'), [], dashboard_esign_icon())
            : dashboard_card('fullmakter', 'E-signering', $url, dashboard_ring($s['old'], $s['outstanding'], (string) $s['outstanding'], $s['old'] > 0 ? 'warn' : 'ice'), [
                dashboard_n($s['outstanding'], 'utestående dokument för signering', 'utestående dokument för signering'),
                dashboard_n($s['signed'], 'signerat senaste veckan', 'signerade senaste veckan'),
                '<span class="dash-tone-warn">' . dashboard_n($s['old'], 'dokument skickades för mer än en vecka sedan', 'dokument skickades för mer än en vecka sedan') . '</span>',
            ], dashboard_esign_icon());
    }
    $lead = '';
    if (flow_copy_core()) {
        $lead = '<p class="att-lead">Din dag på ett ställe: det som ska göras, nya ärenden och bokningar.</p>';
        if ($cards === '') {
            // Knappen är admin-only (samma kontroll som Inställningar); andra får bara texten.
            $cards = '<div class="empty-first"><p><strong>Du har inga appar påslagna än.</strong></p>' . (flow_is_admin()
                ? '<p>Slå på de appar du vill använda, så visas de här som kort.</p><a class="chip chip-primary crm-add" href="' . e(flow_url('index.php?p=installningar')) . '#moduler">Slå på appar</a>'
                : '<p>Be en administratör slå på appar.</p>') . '</div>';
        }
    } elseif ($cards === '') {
        $cards = '<p class="ink-muted">Inga moduler är påslagna.</p>';
    }

    return '<section class="dash"><h1 class="dash-h1">Översikt</h1>' . $lead . '<div class="dash-grid">' . $cards . '</div></section>';
}

/** Vyn «Att göra» (egen sida p=attgora): kärnans standardmeny och tenant ≠ 1. Kund med egen menykrok (tenant 1) och begränsad roll har den inte. Översikten (p=oversikt) visar korten för alla. */
function flow_dashboard_att_gora_on(): bool
{
    return flow_dashboard_on() && function_exists('flow_nav_core_menu') && flow_nav_core_menu() && flow_tenant_id() !== 1;
}

/** Ingången för andra moduler: ny uppgift i användarens egen lista, med länk till anteckningen $note. Kastar InvalidArgumentException vid ogiltig text eller full lista. */
function flow_dashboard_att_gora_add(string $title, string $due, int $note = 0): void
{
    require_once __DIR__ . '/dashboard_attgora.php';
    dashboard_attgora_egna_add($title, $due, null, null, 0, $note);
}

/** Intern notis: en rad idag i kollegans egen lista, med länk till anteckningen. Falskt om personen inte är en kollega i samma kund. Inget skickas. */
function flow_dashboard_att_gora_notify(string $personId, string $title, int $note): bool
{
    require_once __DIR__ . '/dashboard_attgora.php';

    return dashboard_attgora_tilldela_notify($personId, $title, $note);
}

/** Filterflikarna i Att göra (?f=). alla = ingen parameter. */
const DASHBOARD_ATTGORA_FILTER = ['mindag', 'viktigt', 'egna', 'inkorg', 'kalender', 'affarer', 'esign', 'tilldelat_mig', 'tilldelat_andra'];

/** Vyvalen i Att göra ur adressen, vitlistade: f (flik) och grupp (kund). Styr bara visningen; formulären skickar med dem så att valet står kvar efter en åtgärd. @return array<string,string> */
function flow_dashboard_att_gora_vy(): array
{
    return array_filter([
        'f' => in_array($_GET['f'] ?? '', DASHBOARD_ATTGORA_FILTER, true) ? (string) $_GET['f'] : '',
        'grupp' => ($_GET['grupp'] ?? '') === 'kund' ? 'kund' : '',
    ], static fn (string $v): bool => $v !== '');
}

/** Startsidan (adress utan p=): Översikten för kärnkund. Samma villkor som Att göra (en kund med egen meny och begränsad roll behåller sin startsida), egen funktion för den andra betydelsen. */
function flow_dashboard_start_on(): bool
{
    return flow_dashboard_att_gora_on();
}

/** Sidorna p=oversikt (korten, alla kunder) och p=attgora (Att göra, bara kärnkund). Begränsad roll: ingenting händer här, sidan beter sig som förut. */
function dashboard_route(string $page): void
{
    if (!in_array($page, ['oversikt', 'attgora'], true) || !flow_dashboard_on()) {
        return;
    }
    // Knapparna (reminder.toggle/snooze) postar till p=attgora, gamla formulär till p=oversikt: index.php:s POST-väg tar över (CSRF, åtgärd, omdirigering). Utan detta ritades kortvyn och POST:en tappades tyst.
    if (flow_dashboard_att_gora_on() && !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        // attgora.* (egna uppgifter, Inkorg klart/skjut upp) hanteras här, efter inloggning; övriga POST går vidare till index.php.
        if (str_starts_with((string) ($_POST['action'] ?? ''), 'attgora.')) {
            require_once __DIR__ . '/dashboard_attgora.php';
            require_once __DIR__ . '/dashboard_attgora_post.php';
            dashboard_attgora_post();
        }
        return;
    }
    if ($page === 'attgora') {
        if (!flow_dashboard_att_gora_on()) {
            return; // kund med egen meny (tenant 1) och begränsad roll: p=attgora är en okänd sida
        }
        require_once __DIR__ . '/dashboard_attgora.php';
        require_once __DIR__ . '/dashboard_attgora_view.php';
        header('Cache-Control: no-store');
        require_once __DIR__ . '/inkorg/paminnelse.php';
        flow_inkorg_pamin_sweep_page(); // förfallna «påminn om inget svar» öppnar ärendet igen före listan byggs (skickar inget)
        flow_layout('Att göra · Flowstack', 'attgora', dashboard_attgora_html(dashboard_attgora_collect(), flow_flash_text(isset($_GET['flash']) ? (string) $_GET['flash'] : null), isset($_GET['klart']) ? (string) $_GET['klart'] : '', flow_dashboard_att_gora_vy()['f'] ?? 'alla', flow_dashboard_att_gora_vy()['grupp'] ?? ''));
        exit;
    }
    if (flow_dashboard_att_gora_on()) { // kärnkund: nya Översikten (fas 2); tenant 1 och begränsad roll går vägen nedan oförändrad
        require_once __DIR__ . '/dashboard_oversikt.php';
        require_once __DIR__ . '/dashboard_oversikt_view.php';
        header('Cache-Control: no-store');
        flow_layout('Översikt · Flowstack', 'oversikt', dashboard_oversikt_html(dashboard_oversikt_collect()));
        exit;
    }
    $meId = function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    $meName = function_exists('flow_reminder_mina_me_name') ? flow_reminder_mina_me_name() : null;
    $stats = dashboard_collect(dashboard_modules_on(), $meId, $meName);
    header('Cache-Control: no-store');
    flow_layout('Översikt · Flowstack', 'oversikt', dashboard_page_html($stats));
    exit;
}
