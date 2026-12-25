<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_attgora.php';

/**
 * Att göra (egen sida p=attgora för kärnkunder): ren HTML ur dashboard_attgora_collect(). Ingen fråga, inget nät, allt via e().
 * Layout efter mockupen ko_attgora_v1 (scopat i dashboard.css till .att, bara tokens: följer ljust och mörkt tema). Fungerar utan JS.
 * Överst Min dag (försenat och dagens rader), sedan Kommande. Med ?grupp=kund visas samma rader per kund i stället.
 * Påminnelse-rad: kryssruta (reminder.toggle) och snooze 2 tim/2 dagar/1 vecka (reminder.snooze), som förut.
 * Egen uppgift och Inkorg-rad: kryssruta (attgora.done / attgora.inkorg_done), Skjut upp-meny (attgora.snooze / attgora.inkorg_snooze) och Öppna för Inkorg.
 * Filtret ?f= är en vitlista (DASHBOARD_ATTGORA_FILTER) och ändrar bara vad som visas.
 */

/** Sidans adress med vyns filter och gruppering kvar ($over byter eller, med '', tar bort ett val). @param array<string,string> $over */
function dashboard_attgora_url(array $over = []): string
{
    return flow_url('index.php?' . http_build_query(array_filter(['p' => 'attgora'] + $over + flow_dashboard_att_gora_vy(), static fn (string $v): bool => $v !== '')));
}

/** Rubriken Min dag: dagens datum, antal och Flytta försenade till idag (bara mina egna uppgifter, bara när det finns försenade). */
function dashboard_attgora_min_dag_html(array $groups, DateTimeImmutable $now): string
{
    $left = count((array) ($groups['late'] ?? [])) + count((array) ($groups['today'] ?? []));
    $late = count(array_filter((array) ($groups['late'] ?? []), static fn (array $i): bool => ($i['src'] ?? '') === 'egna'));

    return '<div class="att-md"><div class="att-md-t"><h2>Min dag</h2><p>' . e(ucfirst(dashboard_attgora_day_label($now->format('Y-m-d')))) . ' · '
        . ($left === 0 ? 'inget kvar idag' : $left . ' kvar') . '</p></div>'
        . ($late > 0 ? '<form class="att-f" method="post" action="' . e(dashboard_attgora_url()) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="attgora.late_today"><button type="submit" class="att-btn att-btn-s">Flytta försenade till idag (' . $late . ')</button></form>' : '')
        . '</div>';
}

/** Liten av/på-knapp på en egen rad: stjärnan (Viktigt) och Min dag. @param array<string,mixed> $a */
function dashboard_attgora_flag_html(array $a, string $title): string
{
    $on = (int) ($a['on'] ?? 1) === 1; // vad knappen gör: 1 = slå på
    $star = $a['kind'] === 'star';
    $label = $star ? ($on ? 'Markera som viktig' : 'Ta bort Viktigt') : ($on ? 'Lägg till i Min dag' : 'Ta bort ur Min dag');

    return '<form class="att-f" method="post" action="' . e(dashboard_attgora_url()) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e((string) $a['action']) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($on ? 1 : 0) . '">'
        . ($star
            ? '<button type="submit" class="att-stj' . ($on ? '' : ' att-stj-on') . '" title="' . $label . '" aria-label="' . $label . ': ' . e($title) . '">'
                . '<svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.6l2.6 5.3 5.8.8-4.2 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.2-4.1 5.8-.8z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg></button>'
            : '<button type="submit" class="att-act">' . $label . '</button>')
        . '</form>';
}

/** Påminn om signering: menyn visar vem som får mejlet, och först knappen i den skickar. @param array<string,mixed> $a */
function dashboard_attgora_remind_html(array $a): string
{
    $names = implode(', ', array_map(static fn (mixed $n): string => (string) $n !== '' ? (string) $n : 'mottagaren', (array) ($a['to'] ?? [])));

    return '<details class="att-snz"><summary class="att-act">Påminn ▾</summary><div class="att-menu"><div class="att-menu-h">Skicka påminnelse?</div>'
        . '<p class="att-menu-p">Ett mejl med länken till dokumentet skickas till ' . e($names) . '.</p>'
        . '<form class="att-f att-menu-go" method="post" action="' . e(dashboard_attgora_url()) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e((string) $a['action']) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="confirm" value="1">'
        . '<button type="submit" class="att-btn">Skicka påminnelse</button></form></div></details>';
}

/** Tomläget för kund (b3): förklaring och genvägar; genvägen visas bara om modulen är på. */
function dashboard_attgora_empty_html(): string
{
    $on = dashboard_modules_on();
    $links = ($on['reminders'] ? '<a class="chip chip-primary crm-add" href="' . e(flow_url('index.php?p=reminders&ny=1')) . '">+ Ny påminnelse</a> ' : '')
        . ($on['inkorg'] ? '<a href="' . e(flow_tab_url('inkorg')) . '">Gå till Inkorgen</a>' : '');

    return '<div class="empty-first att-empty-box"><p><strong>Inget att göra just nu.</strong></p>'
        . '<p>Lägg till en påminnelse eller skapa ett ärende i Inkorgen, så dyker det upp här.</p>'
        . ($links !== '' ? '<p>' . $links . '</p>' : '') . '</div>';
}

/** Rubrik för en dag i Kommande: «Imorgon · ons 16 dec» eller «Tors 17 dec». */
function dashboard_attgora_day_head(string $day, DateTimeImmutable $now): string
{
    if ($day === '') {
        return '';
    }
    $label = dashboard_attgora_day_label($day);

    return $day === $now->modify('+1 day')->format('Y-m-d') ? 'Imorgon · ' . $label : ucfirst($label);
}

/** Förfallotexten i raden: i Kommande kort dag («Imorgon», «Tors»), annars visningstiden. */
function dashboard_attgora_due_text(array $item, string $group, DateTimeImmutable $now): string
{
    if ($group !== 'upcoming') {
        return (string) ($item['when'] ?? '');
    }
    if ((string) ($item['day'] ?? '') === $now->modify('+1 day')->format('Y-m-d')) {
        return 'Imorgon';
    }

    return ucfirst(explode(' ', (string) ($item['when'] ?? ''), 2)[0]);
}

/**
 * Skjut upp-menyn för egen uppgift och Inkorgsärende. Val: by (2h, 1d, 1w) eller due (Y-m-d) som post-filen förstår.
 * Egen uppgift visar klockslag för 2 timmar; för Inkorg är det dagsupplösning (idag).
 */
function dashboard_attgora_snooze_html(string $action, string $id, string $src, DateTimeImmutable $now): string
{
    $post = e(dashboard_attgora_url());
    $day = static fn (string $mod): string => dashboard_attgora_day_label($now->modify($mod)->format('Y-m-d'));
    $opts = [
        ...($src === 'egna' ? [['by', '2h', 'Om 2 timmar', $now->modify('+2 hours')->format('H:i')]] : []), // Inkorg har bara dagsupplösning
        ['by', '1d', 'Imorgon bitti', $day('+1 day')],
        ['due', $now->modify('+2 days')->format('Y-m-d'), 'Om 2 dagar', $day('+2 days')],
        ['by', 'nw', 'Nästa vecka', $day('next monday')],
    ];
    $form = static fn (string $name, string $value): string => '<input type="hidden" name="' . $name . '" value="' . e($value) . '">';
    $menu = '';
    foreach ($opts as [$name, $value, $label, $right]) {
        $menu .= '<form class="att-f" method="post" action="' . $post . '">' . flow_csrf_field()
            . $form('action', $action) . $form('id', $id) . $form($name, $value)
            . '<button type="submit" class="att-opt">' . e($label) . ' <i>' . e($right) . '</i></button></form>';
    }
    $menu .= '<form class="att-f att-pickform" method="post" action="' . $post . '">' . flow_csrf_field()
        . $form('action', $action) . $form('id', $id)
        . '<input type="date" name="due" required aria-label="Välj datum">'
        . '<button type="submit" class="att-opt att-pick">Välj datum…</button></form>';
    $note = $src === 'inkorg' ? '<div class="att-menu-f">Ett ärende från Inkorg parkeras till valt datum och kommer tillbaka i Idag då.</div>' : '';

    return '<details class="att-snz"><summary class="att-act">Skjut upp ▾</summary>'
        . '<div class="att-menu"><div class="att-menu-h">Skjut upp till</div>' . $menu . $note . '</div></details>';
}

/** Personikon (inline SVG) för tilldelning och «Från». */
function dashboard_attgora_person_icon(): string
{
    return '<svg class="att-ico" width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="2"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
}

/** Initialer ur ett namn, högst två («Sara Lind» → «SL»). */
function dashboard_attgora_initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    return implode('', array_map(static fn (string $p): string => mb_strtoupper(mb_substr($p, 0, 1)), array_slice($parts, 0, 2)));
}

/** Undertexten och «Från»/«Tilldelad»-raden. Inkommande får «Från X» i blått. */
function dashboard_attgora_lines_html(array $item, string $src): string
{
    $sub = (string) ($item['sub'] ?? '');
    $meta = (string) ($item['meta'] ?? '');
    $parts = $sub !== '' ? e($sub) : '';
    if ($meta !== '') {
        $icon = $src === 'tilldelade_mig' || isset($item['assignee']) ? dashboard_attgora_person_icon() : '';
        $parts .= ($parts !== '' ? ' · ' : '') . ($src === 'tilldelade_mig' ? '<span class="att-from">' . $icon . e($meta) . '</span>' : $icon . e($meta));
    }

    return $parts !== '' ? '<small>' . $parts . '</small>' : '';
}

/**
 * Tilldela-menyn på en egen rad (bara när raden har åtgärden attgora.assign). Varje val är ett POST-formulär med person;
 * tomt person (Jag själv, Ta bort tilldelning) tar bort tilldelningen.
 *
 * @param array<string,mixed> $a
 */
function dashboard_attgora_assign_html(array $a, ?array $assignee): string
{
    $post = e(dashboard_attgora_url());
    $cur = (string) ($a['current'] ?? '');
    $me = dashboard_attgora_tilldela_me();
    $form = static function (string $person, string $inner, string $cls = 'att-opt') use ($post, $a): string {
        return '<form class="att-f att-pickrow" method="post" action="' . $post . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="' . e((string) $a['action']) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="person" value="' . e($person) . '">'
            . '<button type="submit" class="' . $cls . '">' . $inner . '</button></form>';
    };
    $av = static fn (string $name): string => '<span class="att-av" aria-hidden="true">' . e(dashboard_attgora_initials($name)) . '</span>';
    $tick = static fn (bool $on): string => $on ? '<i class="att-tick" aria-hidden="true">✓</i>' : '';
    $myName = (string) ($me['name'] ?? '');
    $rows = $form('', $av($myName) . '<span class="att-pn"><b>Jag själv' . ($myName !== '' ? ' (' . e($myName) . ')' : '') . '</b></span>' . $tick($cur === ''));
    foreach ((array) ($a['colleagues'] ?? []) as $c) {
        $rows .= $form((string) $c['id'], $av((string) $c['name']) . '<span class="att-pn"><b>' . e((string) $c['name']) . '</b><small>' . e((string) ($c['email'] ?? '')) . '</small></span>' . $tick($cur === (string) $c['id']));
    }
    $foot = $cur !== '' && $assignee !== null
        ? '<div class="att-menu-foot"><span>Tilldelad: ' . e((string) $assignee['name']) . '</span>' . $form('', 'Ta bort tilldelning', 'att-act') . '</div>'
        : '';

    return '<details class="att-snz att-asg"><summary class="att-act">Tilldela ▾</summary><div class="att-menu att-menu-w"><div class="att-menu-h">Tilldela till</div>'
        . $rows . $foot . '</div></details>';
}

/** Tilldela ▾ på raden Ny uppgift: radioknappen assignee (tomt = ingen). Kollegor ur flow_people() via dashboard_attgora_tilldela_colleagues(). */
function dashboard_attgora_add_assign_html(array $colleagues): string
{
    $opts = '<label class="att-radio"><input type="radio" name="assignee" value="" checked> <span>Ingen</span></label>';
    foreach ($colleagues as $c) {
        $opts .= '<label class="att-radio"><input type="radio" name="assignee" value="' . e($c['id']) . '"> <span>' . e($c['name']) . '</span></label>';
    }

    return '<details class="att-snz att-asg-add"><summary class="att-chip">Tilldela ▾</summary><div class="att-menu att-menu-w"><div class="att-menu-h">Tilldela till</div>'
        . $opts . '<div class="att-menu-f">Tilldelas när du trycker Lägg till. Återkommande uppgifter kan inte tilldelas.</div></div></details>';
}

/** Upprepa ▾ på raden Ny uppgift: radioknappar rep_freq, rep_wd, rep_end, rep_end_n och rep_end_until. Fungerar utan JS. */
function dashboard_attgora_rep_html(): string
{
    $freq = '';
    foreach ([['none', 'Aldrig', ''], ['day', 'Varje dag', 'alla dagar'], ['weekday', 'Varje vardag', 'mån–fre'], ['week', 'Varje vecka', 'vald veckodag'], ['month', 'Varje månad', 'valt datum']] as [$v, $l, $r]) {
        $freq .= '<label class="att-radio att-opt"><input type="radio" name="rep_freq" value="' . $v . '"' . ($v === 'none' ? ' checked' : '') . '> <span>' . $l . '</span>' . ($r !== '' ? ' <i>' . e($r) . '</i>' : '') . '</label>';
    }
    $freq .= '<label class="att-radio att-opt"><input type="radio" name="rep_freq" value="custom"> <span>Eget intervall</span> '
        . '<input type="number" name="rep_every" min="1" max="99" value="1" class="att-num" aria-label="Antal"> '
        . '<select name="rep_unit" aria-label="Enhet"><option value="d">dagar</option><option value="w">veckor</option><option value="m">månader</option></select></label>';
    $days = '';
    foreach (['1' => 'Mån', '2' => 'Tis', '3' => 'Ons', '4' => 'Tors', '5' => 'Fre', '6' => 'Lör', '7' => 'Sön'] as $n => $l) {
        $days .= '<label class="att-wd"><input type="radio" name="rep_wd" value="' . $n . '"><span>' . $l . '</span></label>';
    }
    $ends = '<label class="att-radio"><input type="radio" name="rep_end" value="none" checked> <span>Aldrig</span></label>'
        . '<label class="att-radio"><input type="radio" name="rep_end" value="count"> <span>Efter</span> <input type="number" name="rep_end_n" min="1" max="999" value="10" class="att-num" aria-label="Antal gånger"> gånger</label>'
        . '<label class="att-radio"><input type="radio" name="rep_end" value="until"> <span>På datum</span> <input type="date" name="rep_end_until" aria-label="Slutdatum"></label>';

    return '<details class="att-snz att-rep"><summary class="att-chip">Upprepa ▾</summary><div class="att-menu att-panel">'
        . '<div class="att-pcols"><div class="att-pcol"><div class="att-menu-h">Upprepa</div>' . $freq . '</div>'
        . '<div class="att-pcol"><div class="att-menu-h">Varje vecka på</div><div class="att-days">' . $days . '</div>'
        . '<div class="att-menu-h">Slutar</div>' . $ends . '</div></div>'
        . '<div class="att-menu-f">Veckodag tomt = datumets veckodag. Upprepningen börjar på datumet i raden. Stäng med Upprepa ▾ när du är klar.</div></div></details>';
}

/** Rutan «Fångat från kalendern»: förslag som blir uppgift först med Lägg till. Syns bara om det finns förslag. */
function dashboard_attgora_suggest_html(array $sugg): string
{
    $sugg = array_values(array_filter($sugg, static fn (mixed $s): bool => is_array($s) && is_array($s['add'] ?? null)));
    if ($sugg === []) {
        return '';
    }
    $post = e(dashboard_attgora_url());
    $h = '<div class="att-fang"><div class="att-fang-h"><b>Fångat från kalendern</b> <span>Förslag. Blir en uppgift först när du trycker Lägg till.</span></div>';
    foreach ($sugg as $s) {
        $form = static fn (array $act, string $cls, string $label): string => '<form class="att-f" method="post" action="' . $post . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="' . e((string) $act['action']) . '"><input type="hidden" name="id" value="' . e((string) $act['id']) . '">'
            . '<button type="submit" class="' . $cls . '">' . $label . '</button></form>';
        $h .= '<div class="att-fang-r"><span class="att-star" aria-hidden="true">✦</span>'
            . '<div class="att-t"><b>' . e((string) ($s['title'] ?? '')) . '</b><small>' . e((string) ($s['sub'] ?? '')) . '</small></div>'
            . '<span class="att-src att-src-kalender">Kalender</span>'
            . '<span class="att-due">' . e((string) ($s['when'] ?? '')) . '</span>'
            . $form($s['add'], 'att-btn att-btn-s', 'Lägg till')
            . (is_array($s['hide'] ?? null) ? $form($s['hide'], 'att-act', 'Inte nu') : '')
            . '</div>';
    }

    return $h . '</div>';
}

/** Flikarnas filter. alla = allt; tilldelat_andra = egna uppgifter som har en mottagare. */
function dashboard_attgora_tab_match(string $f, array $i): bool
{
    $src = (string) ($i['src'] ?? '');

    return match ($f) {
        'egna' => $src === 'egna',
        'inkorg' => $src === 'inkorg',
        'kalender' => $src === 'kalender',
        'affarer' => $src === 'affarer',
        'esign' => $src === 'esign',
        'mindag' => ($i['group'] ?? '') !== 'upcoming',
        'viktigt' => !empty($i['star']),
        'tilldelat_mig' => $src === 'tilldelade_mig',
        'tilldelat_andra' => $src === 'egna' && is_array($i['assignee'] ?? null),
        default => true,
    };
}

/** @param array<string,mixed> $item */
function dashboard_attgora_row_html(array $item, string $group, DateTimeImmutable $now): string
{
    $post = e(dashboard_attgora_url());
    $src = (string) ($item['src'] ?? '');
    $label = (string) ($item['src_label'] ?? '');
    $acts = '';
    $star = '';
    $box = '<span class="att-box att-box-none" aria-hidden="true"></span>';
    foreach ((array) ($item['actions'] ?? []) as $a) {
        $kind = (string) ($a['kind'] ?? '');
        $action = (string) ($a['action'] ?? '');
        if ($kind === 'toggle') {
            $box = '<form class="att-f" method="post" action="' . $post . '">' . flow_csrf_field()
                . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="done" value="' . (int) ($a['done'] ?? 1) . '">'
                . '<button type="submit" class="att-box" aria-label="Klar: ' . e((string) ($item['title'] ?? '')) . '"></button></form>';
        } elseif ($kind === 'snooze' && str_starts_with($action, 'attgora.')) {
            $acts .= dashboard_attgora_snooze_html($action, (string) $a['id'], $src, $now);
        } elseif ($kind === 'snooze') { // påminnelser: knapparna som förut
            $names = ['2h' => '2 tim', '1d' => 'Imorgon', '2d' => '2 dagar', '1w' => '1 vecka'];
            foreach ((array) ($a['by'] ?? []) as $by) {
                $acts .= '<form class="att-f" method="post" action="' . $post . '">' . flow_csrf_field()
                    . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="by" value="' . e((string) $by) . '">'
                    . '<button type="submit" class="att-act">' . e($names[$by] ?? (string) $by) . '</button></form>';
            }
        } elseif ($kind === 'assign' && $action === 'attgora.assign') {
            $acts .= dashboard_attgora_assign_html($a, is_array($item['assignee'] ?? null) ? $item['assignee'] : null);
        } elseif ($kind === 'star') {
            $star = dashboard_attgora_flag_html($a, (string) ($item['title'] ?? ''));
        } elseif ($kind === 'my_day') {
            $acts .= dashboard_attgora_flag_html($a, (string) ($item['title'] ?? ''));
        } elseif ($kind === 'esign_remind') {
            $acts .= dashboard_attgora_remind_html($a);
        } elseif ($kind === 'link') {
            $acts .= '<a class="att-act" href="' . e((string) ($a['href'] ?? '')) . '">' . e((string) ($a['label'] ?? 'Öppna')) . '</a>';
        }
    }

    $kb = '';
    foreach (dashboard_attgora_contact_links($item) as $l) { // Svara, Boka, Ring: länkar, inget skickas
        $kb .= '<a class="att-kb" href="' . e($l['href']) . '">' . e($l['label']) . '</a>';
    }

    return '<div class="att-row">' . $box
        . '<div class="att-t"><b>' . e((string) ($item['title'] ?? '')) . '</b>' . dashboard_attgora_lines_html($item, $src) . '</div>'
        . ($kb !== '' ? '<span class="att-kbs">' . $kb . '</span>' : '')
        . '<span class="att-src att-src-' . e($src) . '">' . e($label) . '</span>'
        . '<span class="att-due ' . ($group === 'late' ? 'late' : 'today') . '">' . e(dashboard_attgora_due_text($item, $group, $now)) . '</span>'
        . $acts . $star . '</div>';
}

/** Ångra-rutans text ur «egen:<id>» eller «inkorg:<id>». Id:t slås upp i den egna listan eller i Inkorgen. */
function dashboard_attgora_klart_text(string $klart): string
{
    $own = dashboard_attgora_undo_text($klart); // egen:, tilld:, kal:, in:
    if ($own !== '') {
        return $own;
    }
    $tid = trim(substr($klart, 7));
    $one = dashboard_attgora_post_thread($tid) ?? []; // samma bolags- och modulkontroll som åtgärderna
    // Bara en stängd tråd (Klart) visar ämnet; öppen eller senarelagd tråd visar bara «Klart.».
    if ($one === [] || (string) (flow_inkorg_thread_meta($tid)['status'] ?? 'open') !== 'closed') {
        return 'Klart.';
    }
    // Samma rubrik som i Inkorgen (egen rubrik, annars originalämnet). Fallback: radens subject/first/last.
    $subject = flow_inkorg_display_subject($one);
    if ($subject === '') {
        $subject = trim((string) (($one['subject'] ?? '') ?: (($one['first']['subject'] ?? '') ?: ($one['last']['subject'] ?? ''))));
    }

    return $subject !== '' ? $subject . ' är klart i Inkorg.' : 'Klart.';
}

/**
 * @param array{groups:array<string,list<array<string,mixed>>>, more:array<string,array{label:string,url:string}>, sources:list<string>} $data
 */
function dashboard_attgora_html(array $data, ?string $flash = null, string $klart = '', string $filter = 'alla', string $grupp = ''): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
    $filter = in_array($filter, DASHBOARD_ATTGORA_FILTER, true) ? $filter : 'alla';
    if (in_array($filter, ['affarer', 'esign'], true) && !in_array($filter, (array) ($data['sources'] ?? []), true)) {
        $filter = 'alla'; // källan är av: ingen flik
    }
    $post = e(dashboard_attgora_url());
    $addTo = e(dashboard_attgora_url($filter === 'egna' ? [] : ['f' => ''])); // den nya uppgiften ska synas efteråt, även med ett senare datum
    $colleagues = dashboard_attgora_tilldela_colleagues();
    $h = '<section class="att"><h1 class="dash-h1 att-h1">Att göra</h1>'
        . '<p class="att-lead">Dina uppgifter, påminnelser och ärenden som väntar på dig, från alla appar på ett ställe.</p>'
        . '<form class="att-add" method="post" action="' . $addTo . '">' . flow_csrf_field() . '<input type="hidden" name="action" value="attgora.add">'
        . '<span class="att-plus" aria-hidden="true">+</span>'
        . '<input type="text" name="title" maxlength="200" required placeholder="Ny uppgift" aria-label="Ny uppgift">'
        . '<span class="att-whens" role="radiogroup" aria-label="När">'
        . '<label class="att-chip"><input type="radio" name="when" value="idag" checked> Idag</label>'
        . '<label class="att-chip"><input type="radio" name="when" value="imorgon"> Imorgon</label>'
        . '<label class="att-chip"><input type="radio" name="when" value="datum"> Välj datum</label></span>'
        . '<input type="date" name="due" class="att-due-in" aria-label="Datum">'
        . dashboard_attgora_rep_html()
        . ($colleagues !== [] ? dashboard_attgora_add_assign_html($colleagues) : '')
        . '<button type="submit" class="att-btn">Lägg till</button></form>';
    if ($flash && $klart === '') { // med Ångra-rutan visas inte flashen dubbelt
        $h .= flow_flash_html($flash);
    }

    $all = array_merge(...array_values($data['groups']));
    // Antalet kommer från collect (counts); utan counts räknas det här.
    $tab = static function (string $f, string $name) use ($filter, $all, $data): string {
        $on = $f === $filter;
        $n = (int) ($data['counts'][$f] ?? count(array_filter($all, static fn (array $i): bool => dashboard_attgora_tab_match($f, $i))));

        return '<a class="att-tab' . ($on ? ' att-tab-on' : '') . '" href="' . e(dashboard_attgora_url(['f' => $f === 'alla' ? '' : $f])) . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . e($name) . ' <b>' . $n . '</b></a>';
    };
    $h .= '<nav class="att-tabs" aria-label="Visa">';
    foreach (['alla' => 'Alla', 'mindag' => 'Min dag', 'viktigt' => 'Viktigt', 'egna' => 'Egna', 'inkorg' => 'Inkorg', 'kalender' => 'Kalender'] as $f => $name) {
        $h .= $tab($f, $name);
    }
    if (in_array('affarer', (array) ($data['sources'] ?? []), true)) {
        $h .= $tab('affarer', 'Affärer');
    }
    if (in_array('esign', (array) ($data['sources'] ?? []), true)) {
        $h .= $tab('esign', 'E-signering');
    }
    $h .= '<span class="att-tabs-r">';
    foreach (['tilldelat_mig' => 'Tilldelat mig', 'tilldelat_andra' => 'Tilldelat andra'] as $f => $name) {
        $h .= $tab($f, $name);
    }
    $h .= '</span></nav>';
    $h .= dashboard_attgora_suggest_html((array) ($data['suggestions'] ?? []));

    $seg = static fn (string $g, string $name): string => '<a class="att-seg' . ($g === $grupp ? ' att-seg-on' : '') . '" href="' . e(dashboard_attgora_url(['grupp' => $g])) . '"' . ($g === $grupp ? ' aria-current="true"' : '') . '>' . e($name) . '</a>';
    $h .= '<div class="att-top">' . (in_array($filter, ['alla', 'mindag'], true) && ($all !== [] || $filter === 'mindag') ? dashboard_attgora_min_dag_html($data['groups'], $now) : '')
        . '<div class="att-segs" role="group" aria-label="Gruppera">' . $seg('', 'Per dag') . $seg('kund', 'Per kund') . '</div></div>';

    $shown = 0;
    if ($grupp === 'kund') {
        $items = array_values(array_filter(dashboard_attgora_ordered($data['groups']), static fn (array $i): bool => dashboard_attgora_tab_match($filter, $i)));
        $shown = count($items);
        foreach (dashboard_attgora_by_customer($items) as $c) {
            $h .= '<div class="att-k att-k-kund">' . e($c['name'] !== '' ? $c['name'] : 'Utan kund') . ' <span class="att-cnt">' . count($c['items']) . '</span></div>';
            foreach ($c['items'] as $item) {
                $h .= dashboard_attgora_row_html($item, (string) ($item['group'] ?? 'today'), $now);
            }
        }
    }
    foreach ($grupp === 'kund' ? [] : ['late' => 'Försenat', 'today' => 'Idag', 'upcoming' => 'Kommande'] as $g => $title) {
        $items = array_values(array_filter((array) ($data['groups'][$g] ?? []), static fn (array $i): bool => dashboard_attgora_tab_match($filter, $i)));
        if ($items === []) {
            continue;
        }
        $shown += count($items);
        $h .= '<div class="att-k">' . e($title) . ' <span class="att-cnt">' . count($items) . '</span></div>';
        $day = null;
        foreach ($items as $item) {
            if ($g === 'upcoming' && ($item['day'] ?? '') !== $day) {
                $day = (string) ($item['day'] ?? '');
                $h .= '<div class="att-day">' . e(dashboard_attgora_day_head($day, $now)) . '</div>';
            }
            $h .= dashboard_attgora_row_html($item, $g, $now);
        }
    }
    if ($shown === 0) {
        $h .= $filter === 'viktigt' ? '<p class="att-empty">Inget är markerat som viktigt. Tryck på stjärnan på en egen uppgift, så samlas den här.</p>' : (flow_copy_core() ? dashboard_attgora_empty_html() : '<p class="att-empty">Inget att göra just nu.</p>');
    }
    // Ångra efter Klar: «egen:<id>» eller «inkorg:<id>». Id:t är bara visningsdata; åtgärden kontrollerar det mot den egna listan/Inkorgen.
    if (preg_match('/^(egen|inkorg|kal|in|tilld):.{1,300}$/s', $klart) === 1) {
        $h .= '<form class="att-toast" method="post" action="' . $post . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="attgora.undo"><input type="hidden" name="id" value="' . e($klart) . '">'
            . '<span>' . e(dashboard_attgora_klart_text($klart)) . '</span><button type="submit" class="att-undo">Ångra</button></form>';
    }
    // Ett «Visa alla i Inkorg» per kö som nådde taket (Mina och Otilldelade har egna länkar).
    $more = [];
    foreach ((array) ($data['more'] ?? []) as $key => $m) {
        $name = str_starts_with((string) $key, 'inkorg_mina') ? ' (Mina)' : (str_starts_with((string) $key, 'inkorg_otilldelade') ? ' (Otilldelade)' : '');
        $more[] = '<a href="' . e((string) ($m['url'] ?? '')) . '">Visa alla i ' . e((string) ($m['label'] ?? '')) . e($name) . '</a>';
    }
    if ($more !== []) {
        $h .= '<p class="att-note">' . implode(' · ', $more) . '</p>';
    }

    return $h . '</section>';
}
