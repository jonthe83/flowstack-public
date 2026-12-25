<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/flow_only.php';
require_once __DIR__ . '/fortnox_reconnect.php';
require_once __DIR__ . '/flowstack_floden.php';

function flow_nav_page(string $page): string
{
    if (in_array($page, ['reminder', 'purchase', 'affarer'], true)) {
        return 'reminders'; // affarer: fliken Affärer i Sälj & drift, ingen egen menypost
    }
    $navOwn = function_exists('flow_ext_page_meta') ? flow_ext_page_meta($page, 'nav') : null;
    if (is_string($navOwn) && $navOwn !== '') {
        return $navOwn; // kundens sida anger sin egen menypost (krok pages, nyckeln nav)
    }
    // Kärnsidan Flöden (kund utan eget flöde) hör till Flowstack.
    if ($page === 'floden' && function_exists('flow_ext_page_meta') && flow_nav_core_menu()) {
        return 'flode';
    }
    if (in_array($page, ['logg', 'bugg', 'fel', 'zapier', 'notes', 'kontakter', 'notiser', 'utskick', 'inloggdiag', 'fullmakter', 'sack', 'solkampanj', 'installningar', 'kunder', 'jordtag', 'sok', 'swish-utbetalning'], true)) {
        return 'links';
    }
    if (in_array($page, ['inkorg', 'inkorg-regler', 'inkorg-vyer', 'inkorg-svar', 'inkorg-kontakter'], true)) {
        return 'inkorg';
    }
    return $page;
}

/** Fliklänk med det valda bolaget. who följer inte med. */
function flow_tab_url(string $slug): string
{
    $company = function_exists('flow_selected_company') ? flow_selected_company() : '';
    $query = ['p' => $slug] + ($company !== '' ? ['co' => $company] : []);

    return flow_url('index.php?' . http_build_query($query));
}

/** Kalkylen sidan visar: «sol» (Sol & batteri, landningssidan p=offert) eller «brf» (Elbilsladdare BRF, &kalk=brf). */
function flow_kalkyl_variant(): string
{
    return (string) ($_GET['kalk'] ?? '') === 'brf' ? 'brf' : 'sol';
}

/** Adress till en av de två kalkylerna. Begränsad användare går via kalkyl.php som förut. */
function flow_kalkyl_url(string $variant): string
{
    $brf = $variant === 'brf';
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        return flow_url('kalkyl.php') . ($brf ? '?kalk=brf' : '');
    }

    return flow_tab_url('offert') . ($brf ? '&kalk=brf' : '');
}

/** @return array<string,array{0:string,1:string}> variant => [namn, ikon] */
function flow_kalkyl_choices(): array
{
    $svg = static fn (string $d): string => '<svg class="ks-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';

    return [
        'sol' => ['Sol & batteri', $svg('<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v9.5h13V10"/>')],
        'brf' => ['Elbilsladdare BRF', $svg('<path d="M13 2.8 5.4 13.2h5.2l-.8 8 8.6-11.2h-5.4z"/>')],
    ];
}

/** Sidopanelens Kalkyl-undermeny (.side-slot, från 920 px). Aktiv kalkyl har aria-current. */
function flow_kalkyl_side_html(string $variant): string
{
    $h = '<nav class="ks" aria-label="Kalkyl" data-js="kalkyl-side"><div class="ks-head">Kalkyl</div>';
    foreach (flow_kalkyl_choices() as $key => [$label, $ico]) {
        $on = $key === $variant;
        $h .= '<a class="ks-i' . ($on ? ' is-on" aria-current="page' : '') . '" href="' . e(flow_kalkyl_url($key)) . '">' . $ico . '<span class="ks-t">' . e($label) . '</span></a>';
    }

    return $h . '</nav>';
}

/** Kalkylväljaren i sidan (segment). Syns bara på mobil; på dator är det sidopanelens meny. */
function flow_kalkyl_seg_html(string $variant): string
{
    $h = '<nav class="kalk-seg" aria-label="Välj kalkyl">';
    foreach (flow_kalkyl_choices() as $key => [$label]) {
        $on = $key === $variant;
        $h .= '<a class="kalk-seg-i' . ($on ? ' is-on" aria-current="page' : '') . '" href="' . e(flow_kalkyl_url($key)) . '">' . e($label) . '</a>';
    }

    return $h . '</nav>';
}

/**
 * Appar i sidopanelen och flikraden. Villkoren (begränsad användare, demo, moduler av) bor här och bara här.
 *
 * @return array{items:array<string,array{0:string,1:string}>,restricted:bool,on:string}
 */
function flow_nav_items(string $page): array
{
    $on = flow_nav_page($page);
    $restricted = function_exists('flow_restricted_is_limited') && flow_restricted_is_limited();
    if ($restricted) {
        // Den begränsade rollens meny kommer från kundens katalog (kunder/<mapp>/hooks.php).
        $catalog = flow_ext('catalog');
        $restrictedMenu = is_array($catalog) && is_callable($catalog['restricted_menu'] ?? null) ? $catalog['restricted_menu']() : [];
        $items = is_array($restrictedMenu) ? $restrictedMenu : [];
        $on = $page === 'kalkyl' ? 'offert' : $page;
    } else {
        $items = flow_ext('menu_items', $page);
        if (!is_array($items)) {
            // Kärnans standardmeny för kunder utan egen meny (nyckeln styr ikon och modulspärr).
            // Att göra och CRM byggs av andra spår: posten syns först när deras sida finns (src/nav_prefs.php).
            require_once __DIR__ . '/nav_prefs.php';
            // Ordning: Översikt, Inkorg, Kalender, Kontakter, Att göra, Sälj & drift, Flowstack, Övrigt.
            $items = [];
            if (flow_nav_page_available('oversikt')) {
                require_once __DIR__ . '/dashboard.php';
                $items['oversikt'] = ['Översikt', flow_dashboard_url()];
            }
            $items += [
                'inkorg' => ['Inkorg', flow_tab_url('inkorg')],
                'bookings' => ['Kalender', flow_tab_url('bookings')],
                'kontakter' => ['Kontakter', flow_tab_url('kontakter')],
            ];
            $slots = flow_nav_slot_targets();
            foreach ($slots as $key => $t) {
                if (flow_nav_page_available($t['p'])) {
                    $items[$key] = [$t['label'], flow_tab_url($t['p']) . ($t['query'] === [] ? '' : '&' . http_build_query($t['query']))];
                }
            }
            $items['reminders'] = [flow_reminders_app_name(), flow_tab_url('reminders')];
            $items['flode'] = ['Flowstack', flow_flode_home_href()];
            $items['links'] = ['Övrigt', flow_tab_url('links')];
            if (isset($items[$page])) {
                $on = $page;
            }
            // Platsen markeras när sidan är målets p och query stämmer exakt; ett mål med egen flik (inkorg) kräver query.
            foreach ($slots as $key => $t) {
                $own = isset($items[$t['p']]) && $key !== $t['p'];
                if (isset($items[$key]) && $page === $t['p'] && !($own && $t['query'] === [])
                    && array_diff_assoc($t['query'], array_intersect_key(array_filter($_GET, 'is_string'), $t['query'])) === []) {
                    $on = $key;
                }
            }
        }
    }
    // Kalkyl-menyposten kommer bara från kundens krok menu_items (Flow), så andra tenanter får ingen.
    if (function_exists('flow_app_module_on')) {
        foreach (['inkorg', 'reminders', 'bookings'] as $mod) { // reminders: bara Flows meny har den som post
            if (!flow_app_module_on($mod)) {
                unset($items[$mod]);
            }
        }
    }

    return ['items' => $items, 'restricted' => $restricted, 'on' => $on];
}

/** Ikon (16 px i sidopanelen, större i flikraden) för en app i menyn. */
function flow_nav_icon(string $key, bool $core = false): string
{
    $paths = [
        'inkorg' => '<path d="M3 13l2.5-7.5A2 2 0 0 1 7.4 4h9.2a2 2 0 0 1 1.9 1.5L21 13v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M3 13h5l1.5 2.5h5L16 13h5"/>',
        'reminders' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 20a1.9 1.9 0 0 0 3.4 0"/>',
        'bookings' => '<rect x="3" y="4.5" width="18" height="16" rx="1"/><path d="M3 9.5h18M8 3v3.5M16 3v3.5"/>',
        'ordrar' => '<path d="M21 8l-9-5-9 5 9 5z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/>',
        'flode' => '<path d="M21 8l-9-5-9 5 9 5z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/>',
        'offert' => '<rect x="5" y="3" width="14" height="18" rx="1"/><path d="M8.5 7h7M8.5 11h2M13.5 11h2M8.5 15h2M13.5 15h2"/>',
        'attgora' => '<path d="M4 12.5l4.5 4.5L20 6.5"/>',
        'oversikt' => '<rect x="3" y="3" width="7.5" height="9" rx="1"/><rect x="13.5" y="3" width="7.5" height="5" rx="1"/><rect x="13.5" y="11" width="7.5" height="10" rx="1"/><rect x="3" y="15" width="7.5" height="6" rx="1"/>',
        'kontakter' => '<circle cx="12" cy="8" r="4"/><path d="M4 20c0-4.4 3.6-8 8-8s8 3.6 8 8"/>',
        'links' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1"/>',
        'solkampanj' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/>',
    ];

    if ($core) { // Sälj & drift i kärnmenyn: trendikon (flows Påminnelser behåller klockan)
        $paths['reminders'] = '<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>';
    }

    return '<svg class="tab-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$key] ?? $paths['links']) . '</svg>';
}

function flow_module_nav(string $page): string
{
    ['items' => $items, 'restricted' => $restricted, 'on' => $on] = flow_nav_items($page);
    // Märket räknas bara på Inkorgens sidor (läser alla ärenden).
    $unread = $on === 'inkorg' && function_exists('flow_inkorg_unread_count') ? flow_inkorg_unread_count() : 0;
    $core5 = !$restricted && flow_nav_core_menu();
    $mobOrder = ['oversikt' => 'tab-m1', 'inkorg' => 'tab-m2', 'bookings' => 'tab-m3', 'attgora' => 'tab-m4', 'links' => 'tab-m5'];
    ob_start();
    echo '<nav class="tabs" aria-label="Moduler">';
    foreach ($items as $key => [$label, $href]) {
        $badge = $key === 'inkorg' && $unread > 0 ? ' <span class="tab-count" aria-label="' . $unread . ' olästa">' . $unread . '</span>' : '';
        $full = $restricted && $key === 'solkampanj' ? ' data-flow-full="1"' : '';
        $cls = 'tab';
        // Mobil: Övrigt heter Mer och bär Kalkyl; Kalkyl har ingen egen flik i flikraden (utom för begränsad användare).
        if (!$restricted && $key === 'links') {
            $cls .= ' tab-mer' . ($on === 'offert' ? ' is-on-m' : '');
        }
        if ($core5) {
            // Mobilens fem flikar (Översikt, Inkorg, Kalender, Att göra, Mer); övriga bara på dator (nås via Mer).
            if (isset($mobOrder[$key])) {
                $cls .= ' tab-mob ' . $mobOrder[$key];
            } else {
                $cls .= ' tab-desk';
            }
            if ($key === 'links' && !isset($mobOrder[$on]) && $on !== 'oversikt' && $page !== 'oversikt' && !str_contains($cls, 'is-on-m')) {
                $cls .= ' is-on-m';
            }
        }
        if (!$restricted && $key === 'offert' && !str_contains($cls, 'tab-desk')) {
            $cls .= ' tab-desk';
        }
        $inner = '<span class="tab-ico">' . flow_nav_icon($key, $core5) . '</span><span class="tab-label">' . e($label) . '</span>';
        if (!$restricted && $key === 'links') {
            $inner = '<span class="tab-ico">' . flow_nav_icon($key) . '</span><span class="tab-label"><span class="tab-l-desk">' . e($label) . '</span><span class="tab-l-mob">Mer</span></span>';
        }
        $on === $key
            ? printf('<a class="%s is-on" href="%s" aria-current="page"%s>%s%s</a>', $cls, e($href), $full, $inner, $badge)
            : printf('<a class="%s" href="%s"%s>%s%s</a>', $cls, e($href), $full, $inner, $badge);
    }
    if (!$restricted && flow_nav_core_menu() && !isset($items['links'])) {
        // Mobil: Mer leder till Alla appar (CSS visar fliken bara under 920 px).
        $mer = flow_nav_page($page) === 'links' && !isset($items[$on]); // inte bredvid en annan aktiv flik (Kontakter är en egen flik)
        printf('<a class="tab tab-mer tab-mob-only%s" href="%s"%s><span class="tab-ico">%s</span><span class="tab-label">Mer</span></a>',
            $mer ? ' is-on' : '', e(flow_tab_url('links')), $mer ? ' aria-current="page"' : '', flow_nav_icon('links'));
    }
    echo '</nav>';
    return ob_get_clean();
}

/** Kärnans standardmeny (meny v1) gäller: kunden har ingen egen menykrok (Flow har) och användaren är inte begränsad. */
function flow_nav_core_menu(): bool
{
    return !flow_ext_has('menu_items') && !(function_exists('flow_restricted_is_limited') && flow_restricted_is_limited());
}

/** Favoriter överst i sidopanelen (bara kärnans meny, bara om minst en). Dolda appar utelämnas. */
function flow_chrome_favoriter_html(string $page): string
{
    try { // den lata inläsningen (links.php) kan fallera: chrome på alla sidor får inte stanna av det
        require_once __DIR__ . '/nav_prefs.php';
        $prefs = flow_nav_pref_get();
        if (array_filter($prefs, static fn (array $p): bool => $p['favorite'] && !$p['hidden']) === []) {
            return '';
        }
        require_once __DIR__ . '/links.php';
        $rows = '';
        foreach (flow_apps_for_all()['apps'] as $r) {
            $p = $prefs[$r['key']] ?? null;
            if ($p === null || !$p['favorite'] || $p['hidden']) {
                continue;
            }
            $on = (string) ($_GET['p'] ?? $page) === $r['key'];
            $ext = $r['external'] ? ' target="_blank" rel="noopener noreferrer"' : '';
            $info = is_array($r['item'][3] ?? null) ? $r['item'][3] : (flow_ovrigt_link_meta()[$r['label']] ?? []);
            $rows .= '<a class="tab fav-item' . ($on ? ' is-on' : '') . '" href="' . e($r['href']) . '"' . $ext . ($on ? ' aria-current="page"' : '') . '><span class="fav-ico" aria-hidden="true">' . flow_ovrigt_svg((string) ($info['icon'] ?? 'dot')) . '</span><span class="tab-label">' . e($r['label']) . '</span></a>';
        }

        return $rows === '' ? '' : '<div class="side-label fav-label">Favoriter</div><nav class="tabs fav-list" aria-label="Favoriter">' . $rows . '</nav>';
    } catch (Throwable) {
        return '';
    }
}

/**
 * Användarens favoriter för Mer-sidan (samma urval och ikoner som sidopanelens favoriter). Tom lista vid fel eller utan favoriter.
 *
 * @return list<array{key:string,p:string,label:string,href:string,icon_html:string,external:bool}>
 */
function flow_nav_mer_favorites(): array
{
    try {
        require_once __DIR__ . '/nav_prefs.php';
        $prefs = flow_nav_pref_get();
        if (array_filter($prefs, static fn (array $p): bool => $p['favorite'] && !$p['hidden']) === []) {
            return [];
        }
        require_once __DIR__ . '/links.php';
        $out = [];
        foreach (flow_apps_for_all()['apps'] as $r) {
            $p = $prefs[$r['key']] ?? null;
            if ($p === null || !$p['favorite'] || $p['hidden']) {
                continue;
            }
            $info = is_array($r['item'][3] ?? null) ? $r['item'][3] : (flow_ovrigt_link_meta()[$r['label']] ?? []);
            parse_str((string) parse_url((string) $r['href'], PHP_URL_QUERY), $q);
            $out[] = ['key' => (string) $r['key'], 'p' => !$r['external'] && is_string($q['p'] ?? null) ? $q['p'] : '', 'label' => (string) $r['label'], 'href' => (string) $r['href'], 'icon_html' => flow_ovrigt_svg((string) ($info['icon'] ?? 'dot')), 'external' => (bool) $r['external']];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Appar-raderna på Mer-sidan: menyposter utan egen flik, utan dem som redan är favorit (nyckel eller p= i hrefen) och utan Kontakter när den är standardfavorit.
 *
 * @param array<string,array{0:string,1:string}> $items
 * @param list<array{key:string,p:string}> $favs
 * @return list<array{key:string,label:string,href:string}>
 */
function flow_nav_mer_appar_rows(array $items, array $favs, bool $kontakterDefault): array
{
    $skip = array_merge(array_column($favs, 'key'), array_filter(array_column($favs, 'p'), static fn (string $p): bool => $p !== ''));
    $out = [];
    foreach ($items as $key => [$label, $href]) {
        parse_str((string) parse_url((string) $href, PHP_URL_QUERY), $q);
        $p = is_string($q['p'] ?? null) ? $q['p'] : '';
        if (in_array($key, ['oversikt', 'attgora', 'inkorg', 'bookings', 'links', 'offert'], true) || ($key === 'kontakter' && $kontakterDefault)
            || in_array((string) $key, $skip, true) || ($p !== '' && in_array($p, $skip, true))) {
            continue;
        }
        $out[] = ['key' => (string) $key, 'label' => (string) $label, 'href' => (string) $href];
    }

    return $out;
}

/** Undermeny för Flowstack: ett flöde per rad (kundens krok pages). Tom när kunden saknar flöden. */
function flow_flode_side_html(string $page = ''): string
{
    $rows = '';
    foreach (flow_flode_flows() as $f) {
        $on = $page === $f['p'];
        $rows .= '<a class="tab fav-item' . ($on ? ' is-on' : '') . '" href="' . e(flow_tab_url($f['p'])) . '"' . ($on ? ' aria-current="page"' : '') . '><span class="fav-ico flode-ico" aria-hidden="true">' . flow_nav_icon('flode', true) . '</span><span class="tab-label">' . e($f['label']) . '</span></a>';
    }

    return $rows === '' ? '' : '<div class="fav-sub"><div class="side-label">Flöden</div>' . $rows . '</div>';
}

/** Länk som byter bolag men stannar kvar på samma sida med sidans egna filter. */
function flow_chrome_company_url(string $page, string $company): string
{
    if ($page === 'flode') {
        return flow_url('index.php?' . http_build_query(['p' => 'flode', 'co' => $company]));
    }
    if ($page === 'ordrar' && function_exists('flow_ordrar_url')) {
        return flow_ordrar_url(['co' => $company]);
    }
    if ($page === 'bookings') {
        // Kontorsbyte: samma vecka och vy, filtret börjar om på den inloggades förval.
        $q = ['p' => 'bookings', 'co' => $company];
        $w = (int) ($_GET['w'] ?? 0);
        if ($w !== 0) {
            $q['w'] = $w;
        }
        if (function_exists('flow_booking_view') && flow_booking_view() === 'month') {
            $q['view'] = 'month';
        } elseif (function_exists('flow_booking_view') && flow_booking_view() === 'day') {
            unset($q['w']);
            $q['view'] = 'day';
            $q['d'] = flow_calendar_focus_day()->format('Y-m-d');
        } elseif (function_exists('flow_booking_view') && flow_booking_view() === 'list') {
            $q['view'] = 'list';
            $range = function_exists('flow_calendar_list_range') ? flow_calendar_list_range() : 'week';
            $q['range'] = $range;
            if ($range === 'today' && function_exists('flow_calendar_focus_day')) {
                unset($q['w']);
                $q['d'] = flow_calendar_focus_day()->format('Y-m-d');
            }
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if (in_array($page, ['reminders', 'reminder', 'purchase'], true) && function_exists('flow_reminders_url')) {
        // Ett aktivt personval (eller Alla) följer med där det finns; annars bolagets eget val.
        return flow_reminders_url(['co' => $company, 'who' => flow_reminder_who_for_company($company), 'open' => null]);
    }
    $ownCompanyUrl = function_exists('flow_ext_page_meta') ? flow_ext_page_meta($page, 'company_url') : null;
    if (is_callable($ownCompanyUrl)) {
        return (string) $ownCompanyUrl($company);
    }
    $p = flow_page_slug((string) ($_GET['p'] ?? $page));
    $q = ['p' => $p, 'co' => $company];
    if (in_array($page, ['offert', 'kalkyl'], true) && flow_kalkyl_variant() === 'brf') {
        $q['kalk'] = 'brf'; // bolagsbytet stannar på Elbilsladdare BRF
    }
    return flow_url('index.php?' . http_build_query($q));
}

/**
 * Bolagsknapparna i menyn: kundens bolag (id => etikett) ur bolagskatalogen. Ordningen är katalogens, eller krokens
 * company_menu_order om den finns (bara bolag i katalogen visas). Kund utan bolag får inga knappar.
 *
 * @return array<string, string>
 */
function flow_chrome_company_items(): array
{
    $catalog = function_exists('flow_app_company_catalog') ? flow_app_company_catalog() : [];
    $order = array_keys($catalog);
    $menu = function_exists('flow_customer_catalog') ? flow_customer_catalog('company_menu_order') : null;
    if (is_array($menu)) {
        $order = array_values(array_filter($menu, static fn (mixed $id): bool => is_string($id) && isset($catalog[$id])));
    }
    $items = [];
    foreach ($order as $id) {
        $items[$id] = $catalog[$id];
    }

    return $items;
}

function flow_chrome_company_html(string $page): string
{
    $company = flow_selected_company();
    $items = flow_chrome_company_items();
    $companyKeys = array_keys($items);
    $allOffices = $page === 'kontakter' && function_exists('flow_kontakter_all_offices') && flow_kontakter_all_offices();
    if ($page === 'kontakter' && $items !== []) {
        $items = ['alla' => 'Alla kontor'] + $items;
    }
    $actor = function_exists('flow_actor_companies') ? flow_actor_companies() : null;
    if ($actor === []) {
        $items = [];
    } elseif (is_array($actor) && $actor !== []) {
        $filtered = [];
        foreach ($items as $key => $label) {
            if ($key === 'alla') {
                // «Alla kontor» när aktören har alla bolagen i menyn (för Flow: Huvudkontor och Filial, som förut).
                if ($companyKeys !== [] && array_diff($companyKeys, $actor) === []) {
                    $filtered[$key] = $label;
                }
                continue;
            }
            if (in_array($key, $actor, true)) {
                $filtered[$key] = $label;
            }
        }
        if ($filtered !== []) {
            $items = $filtered;
        }
    }
    if (function_exists('flow_app_companies_on')) {
        $coOn = flow_app_companies_on();
        foreach (array_keys($items) as $key) {
            if ($key === 'alla' ? count($coOn) < 2 : !in_array($key, $coOn, true)) {
                unset($items[$key]);
            }
        }
    }
    if ($items === []) {
        return ''; // kund utan bolag, eller inga bolag på: ingen väljare
    }
    $inkorg = flow_nav_page($page) === 'inkorg' && function_exists('flow_inkorg_box');
    if ($inkorg) {
        // Inkorgen: separat inkorg per bolag, förvalt efter inloggad person.
        $company = flow_inkorg_box();
    }
    ob_start();
    echo '<div class="chrome-company' . (count($items) === 3 ? ' has-3' : '') . '" role="group" aria-label="Val">';
    foreach ($items as $key => $label) {
        if ($inkorg && function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live($key)) {
            $href = flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'box' => $key, 'co' => $key]));
            $on = $company === $key;
            printf(
                '<a class="chip%s" href="%s" aria-label="%s"%s>%s</a>',
                $on ? ' is-on' : '',
                e($href),
                e($label),
                $on ? ' aria-current="true"' : '',
                e($label)
            );
            continue;
        }
        $href = $inkorg
            ? flow_url('index.php?' . http_build_query(array_filter(['p' => $page, 'box' => $key, 'co' => $key])))
            : flow_chrome_company_url($page, $key);
        $on = $key === 'alla' ? $allOffices : (!$allOffices && $company === $key);
        printf(
            '<a class="chip%s" href="%s" aria-label="%s"%s>%s</a>',
            $on ? ' is-on' : '',
            e($href),
            e($label),
            $on ? ' aria-current="true"' : '',
            e($label)
        );
    }
    echo '</div>';
    return ob_get_clean();
}

function flow_theme_toggle_html(): string
{
    $sun = '<svg class="chrome-theme-ico is-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/></svg>';
    $moon = '<svg class="chrome-theme-ico is-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A8.5 8.5 0 1 1 11.2 3a6.5 6.5 0 0 0 9.8 9.8Z"/></svg>';
    return '<button type="button" class="chrome-theme" data-js="theme-toggle" aria-label="Byt mellan mörkt och ljust läge" title="Byt mellan mörkt och ljust läge">'
        . $sun . $moon . '</button>';
}

/** En sida lägger sin egen undermeny i sidopanelen (mappar, vyer) genom att anropa den här före flow_layout(). Tom som standard. */
function flow_side_slot_set(string $html): void
{
    $GLOBALS['_FLOW_SIDE_SLOT'] = $html;
}

/** Inloggad persons visningsnamn för arbetsytan överst i sidopanelen. Tom när inget är känt. */
function flow_chrome_user_name(): string
{
    try {
        if (flow_chrome_is_demo_guest()) {
            return 'Demoanvändare';
        }
        $person = function_exists('flow_inkorg_linked_person') ? flow_inkorg_linked_person() : null;
        if (!is_array($person) && function_exists('flow_personal_login_person')) {
            $person = flow_personal_login_person();
        }
        $name = is_array($person) ? trim((string) ($person['name'] ?? '')) : '';
        if ($name === '' && function_exists('flow_auth_user_email')) {
            $name = trim((string) flow_auth_user_email());
        }

        return $name;
    } catch (Throwable) {
        return '';
    }
}

/** Arbetsytan: logga eller initialer, märkets namn och användaren. Länken är den gamla loggans länk. */
function flow_chrome_workspace_html(string $href, string $user, string $fullAttr = ''): string
{
    $brand = flow_brand();
    // Kundens egen domän (config/tenant_settings platform_domain) står som namn när den finns, som bilderna visar app.example.com.
    $domain = function_exists('flow_platform_domain') ? flow_platform_domain() : '';
    $label = $domain !== '' && $domain !== 'flowstack.example.test' ? $domain : $brand['name'];

    return '<a class="brand" href="' . e($href) . '"' . $fullAttr . ' title="' . e($brand['name']) . '">'
        . '<span class="brand-logo" aria-hidden="true">' . $brand['logo_html'] . '</span>'
        . '<span class="brand-text"><span class="brand-name">' . e($label) . '</span>'
        . ($user !== '' ? '<span class="brand-user">' . e($user) . '</span>' : '')
        . '</span></a>';
}

/** Tema och inställningar i sidopanelens fot. Inställningar finns bara när länken finns i Övrigt i dag. */
function flow_chrome_foot_html(): string
{
    $gear = '';
    if (function_exists('flow_public_links')) {
        foreach (flow_public_links() as $link) {
            if (($link[0] ?? '') === 'Inställningar' && is_string($link[1] ?? null)) {
                $gear = '<a class="chrome-gear" href="' . e($link[1]) . '" aria-label="Inställningar" title="Inställningar">'
                    . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9c.3.6.9 1 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg></a>';
                break;
            }
        }
    }

    // Samma formulär och knapp som i begränsad vy. Demo har utloggning i dag (Övrigt), så den visas även där.
    $logout = '';
    if (function_exists('flow_auth_ok') && flow_auth_ok()) {
        $logout = '<form method="post" action="' . e(flow_url('index.php')) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="logout"><button type="submit" class="chip">Logga ut</button></form>';
    }

    $all = '';
    if (flow_nav_core_menu()) {
        $all = '<a class="side-allapps' . (flow_nav_page((string) ($_GET['p'] ?? '')) === 'links' ? ' is-on' : '') . '" href="' . e(flow_tab_url('links')) . '">Alla appar och hantera…</a>';
    }

    return $all . '<div class="side-foot">' . flow_theme_toggle_html() . $gear . $logout . '</div>';
}

/** Enda stället där sidopanelen (på mobil flikraden) byggs — alla undersidor får samma chrome. */
function flow_restricted_chrome_html(string $page): string
{
    $href = !function_exists('flow_restricted_home') || flow_restricted_home() === '' ? flow_url('index.php') : flow_restricted_home();
    ob_start();
    ?>
    <header class="chrome" data-restricted="1">
        <div class="top">
            <?= flow_chrome_workspace_html($href, '', ' data-flow-full="1"') ?>
        </div>
        <div class="side-label">Appar</div>
        <?= flow_module_nav($page) ?>
        <div class="side-slot" data-js="side-slot"><?= (string) ($GLOBALS['_FLOW_SIDE_SLOT'] ?? '') ?></div>
        <div class="side-foot is-restricted">
            <?= flow_theme_toggle_html() ?>
            <form method="post" action="<?= e(flow_url('index.php')) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="chip">Logga ut</button>
            </form>
        </div>
    </header>
    <?php
    return (string) ob_get_clean();
}

/** Globalt sökfält. Tomt för kund som har det av (Flow): layouten är då oförändrad. */
function flow_chrome_sok_html(): string
{
    if (!function_exists('flow_sok_on') || !flow_sok_on()) {
        return '';
    }
    require_once __DIR__ . '/sok/SokPage.php';

    return sok_form_html();
}

function flow_chrome_html(string $page): string
{
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        return flow_restricted_chrome_html($page);
    }
    $home = flow_tab_url(function_exists('flow_app_home_slug') ? flow_app_home_slug() : 'reminders');
    // Översikten bakom loggan för kund utan egen meny. Övriga får sin gamla länk oförändrad.
    require_once __DIR__ . '/dashboard.php';
    $home = flow_dashboard_home($home);
    $slot = (string) ($GLOBALS['_FLOW_SIDE_SLOT'] ?? '');
    $core = flow_nav_core_menu();
    if ($core && $slot === '' && flow_nav_page($page) === 'flode') {
        $slot = flow_flode_side_html($page);
    }
    if (!$core && $slot === '' && flow_nav_page($page) === 'links') {
        // Övrigt och verktygen som är egna sidor: samma undermeny, aktiv post följer sidan.
        // Den lata inläsningen (bootstrap) tar inte alltid med links.php, så den hämtas här.
        try {
            require_once __DIR__ . '/links.php';
            $slot = flow_ovrigt_side_html($page === 'solkampanj' ? 'solkampanj' : (string) ($_GET['p'] ?? ''));
        } catch (Throwable $e) {
            $slot = '';
        }
    }
    ob_start();
    ?>
    <header class="chrome">
        <div class="top">
            <?= flow_chrome_workspace_html($home, flow_chrome_user_name()) ?>
        </div>
        <?= flow_chrome_sok_html() ?>
        <?= flow_chrome_company_html($page) . ($core ? flow_chrome_favoriter_html($page) : '') ?>
        <div class="side-label">Appar</div>
        <?= flow_module_nav($page) ?>
        <div class="side-slot" data-js="side-slot"><?= $slot ?></div>
        <?= flow_chrome_foot_html() ?>
    </header>
    <?php
    return (string) ob_get_clean();
}

/**
 * Mobilens Mer-sida (Övrigt): bolagsväljare, tema, sökfältet (när sök är på) och de två kalkylerna (Sol & batteri, Elbilsladdare BRF) överst. Syns bara under 920 px (CSS).
 * Kalkyl visas bara när Kalkyl-fliken visas i dag för användaren.
 */
function flow_mobile_mer_html(string $page): string
{
    if ($page !== 'links' || (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited())) {
        return '';
    }
    $items = flow_nav_items($page)['items'];
    $brand = flow_brand();
    $kalkyl = '';
    if (isset($items['offert'])) {
        $rows = '';
        foreach (flow_kalkyl_choices() as $key => [$label, $ico]) {
            $rows .= '<a class="mer-row" href="' . e(flow_kalkyl_url($key)) . '"><span class="mer-row-ico">' . $ico . '</span>'
                . '<span class="mer-row-label">' . e($label) . '</span><span class="mer-chev" aria-hidden="true">›</span></a>';
        }
        $kalkyl = '<section class="mer-sec" aria-label="Kalkyl"><h2 class="mer-kicker">Kalkyl</h2><div class="mer-list">' . $rows . '</div></section>';
    }
    // Sök på mobil: bottenfliken är menyn, så sökfältet ligger här. Tomt när sök är av (Flow).
    require_once __DIR__ . '/sok/SokPage.php';
    $sok = '';
    $sokForm = sok_form_html();
    if ($sokForm !== '') {
        $sok = '<section class="mer-sec mer-sok" aria-label="Sök"><h2 class="mer-kicker">Sök</h2>' . $sokForm . '</section>';
    }

    // Översikten först på Mer-sidan (alla kunder, även Flow): bottenflikarna är orörda, så mobilen når den här.
    $oversikt = flow_nav_core_menu() ? '' : '<section class="mer-sec mer-ov" aria-label="Översikt"><div class="mer-list"><a class="mer-row" href="' . e(flow_tab_url('oversikt')) . '"><span class="mer-row-ico">' . flow_nav_icon('oversikt') . '</span>'
        . '<span class="mer-row-label">Översikt</span><span class="mer-chev" aria-hidden="true">›</span></a></div></section>';

    // Favoriter och Appar (bara kärnmenyn): Kontakter är standardfavorit när användaren saknar egna favoriter.
    $favApp = '';
    if (flow_nav_core_menu()) {
        $row = static fn (string $href, string $ico, string $label, string $ext = ''): string => '<a class="mer-row" href="' . e($href) . '"' . $ext . '><span class="mer-row-ico">' . $ico . '</span>'
            . '<span class="mer-row-label">' . e($label) . '</span><span class="mer-chev" aria-hidden="true">›</span></a>';
        $own = flow_nav_mer_favorites();
        $rows = '';
        foreach ($own as $f) {
            $rows .= $row($f['href'], $f['icon_html'], $f['label'], $f['external'] ? ' target="_blank" rel="noopener noreferrer"' : '');
        }
        if ($own === []) {
            $rows = $row(flow_tab_url('kontakter'), flow_nav_icon('kontakter'), 'Kontakter');
        }
        $favApp = '<section class="mer-sec mer-fav" aria-label="Favoriter"><h2 class="mer-kicker">Favoriter</h2><div class="mer-list">' . $rows . '</div></section>';
        $rows = '';
        foreach (flow_nav_mer_appar_rows($items, $own, $own === []) as $a) {
            $rows .= $row($a['href'], flow_nav_icon($a['key'], true), $a['label']);
        }
        if ($rows !== '') {
            $favApp .= '<section class="mer-sec mer-appar" aria-label="Appar"><h2 class="mer-kicker">Appar</h2><div class="mer-list">' . $rows . '</div></section>';
        }
    }

    return '<div class="mer-top" data-js="mer-top"><span class="mer-mark" aria-hidden="true">' . e($brand['short']) . '</span>'
        . flow_chrome_company_html($page) . flow_theme_toggle_html() . '</div>' . $oversikt . $sok . $favApp . $kalkyl;
}

/** Mobilens/paddans topprad: loggan leder till Översikten (alla kunder). Dold ≥920 px (CSS, skrivbordet har loggan i sidopanelen). Tom för begränsad roll. Inloggningssidan ritas av password_login.php och går inte hit. */
function flow_mobile_logo_html(string $page = ''): string
{
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        return ''; // begränsad roll har sin egen topp (flow_restricted_chrome_html)
    }
    require_once __DIR__ . '/dashboard.php'; // flow_main_body körs före flow_chrome_html i JSON-skalet
    $brand = flow_brand(); // begränsad roll har returnerat ovan, så flow_dashboard_on() är sant: loggan går alltid till Översikten

    $on = $page === 'oversikt';
    // Samma namn som sidopanelens arbetsyta (kundens egen domän, annars märkets namn).
    $domain = function_exists('flow_platform_domain') ? flow_platform_domain() : '';
    $label = $domain !== '' && $domain !== 'flowstack.example.test' ? $domain : $brand['name'];

    // Temaknappen ligger bredvid länken, aldrig inuti den. Syns även på Mer-sidan; mer-top döljer sitt märke och sin knapp (CSS).
    return '<div class="m-top"><a class="m-logo' . ($on ? ' is-on' : '') . '" href="' . e(flow_dashboard_url()) . '"' . ($on ? ' aria-current="page"' : '') . ' aria-label="' . e('Översikt – ' . $label) . '"><span class="brand-logo" aria-hidden="true">' . $brand['logo_html'] . '</span>'
        . '<span class="m-co">' . e($label) . '</span></a>' . flow_theme_toggle_html() . '</div>';
}

/** Innehållet i <main>: sidans egen html, på Övrigt med mobilens Mer-block före, överst mobilens logga (Översikten). */
function flow_main_body(string $page, string $body): string
{
    return (function_exists('flow_sfa_banner_html') ? flow_sfa_banner_html() : '') . flow_mobile_logo_html($page) . flow_mobile_mer_html($page) . $body;
}

function flow_theme_class(): string
{
    $cookie = (string) ($_COOKIE['flow_theme'] ?? '');
    // Ljust är standard. Mörkt läge är ett val som kakan minns.
    return $cookie === 'dark' ? 'theme-dark' : 'theme-light';
}

/** @font-face mot egna woff2. Tom sträng om en fil saknas — då används Google-länken. */
function flow_font_face_css(): string
{
    if (!function_exists('flow_fonts_hosted_locally') || !flow_fonts_hosted_locally()) {
        return '';
    }
    $range = 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD';
    $css = '';
    foreach (flow_self_hosted_font_rels() as $rel) {
        $base = basename($rel, '.woff2');
        $family = '';
        $weight = '';
        if ($base === 'geist-latin-var') {
            $family = 'Geist';
            $weight = '100 900';
        } elseif (str_starts_with($base, 'inter-latin-')) {
            $family = 'Inter';
            $weight = substr($base, strlen('inter-latin-'));
        } elseif (str_starts_with($base, 'ibm-plex-mono-latin-')) {
            $family = 'IBM Plex Mono';
            $weight = substr($base, strlen('ibm-plex-mono-latin-'));
        }
        if ($family === '' || ($weight !== '100 900' && preg_match('/^[1-9]00$/', $weight) !== 1)) {
            continue;
        }
        $url = function_exists('flow_asset_url') ? flow_asset_url($rel) : '/' . $rel;
        $css .= '@font-face{font-family:"' . $family . '";font-style:normal;font-weight:' . $weight
            . ';font-display:swap;src:url("' . $url . '") format("woff2");unicode-range:' . $range . ';}';
    }

    return $css;
}

function flow_font_link_tags(): string
{
    $preload = '';
    if (function_exists('flow_fonts_hosted_locally') && flow_fonts_hosted_locally() && function_exists('flow_asset_url')) {
        $href = e(flow_asset_url('assets/fonts/geist-latin-var.woff2'));
        $preload = '<link rel="preload" as="font" type="font/woff2" href="' . $href . '" crossorigin>' . "\n    ";
    }
    $faces = flow_font_face_css();
    if ($faces === '') {
        return '';
    }

    return $preload . '<style>' . $faces . '</style>';
}

/**
 * Sidor där app.js binder. Övriga hela dokument hoppar över scriptet.
 * Skalet läser samma lista och hämtar filen först när man byter dit.
 *
 * @return list<string>
 */
function flow_app_js_pages(): array
{
    $pages = ['reminders', 'reminder', 'bookings', 'kalkyl', 'ordrar', 'flode']; // offert kommer från kundens krok pages (app_js)
    // Kundens sidor med app_js i krokposten (kroken pages) läggs sist, i krokens ordning.
    $ext = function_exists('flow_ext') ? flow_ext('pages') : null;
    foreach (is_array($ext) ? array_keys($ext) : [] as $slug) {
        if (flow_ext_page_meta((string) $slug, 'app_js') === true) {
            $pages[] = (string) $slug;
        }
    }

    return $pages;
}

function flow_page_needs_app_js(string $page): bool
{
    return in_array($page, flow_app_js_pages(), true);
}

/**
 * Kundens sidor med egen menypost (krok pages, nyckeln nav): sida => menypost. shell.js markerar fliken med den.
 *
 * @return array<string, string>
 */
function flow_nav_pages(): array
{
    $pages = [];
    $ext = function_exists('flow_ext') ? flow_ext('pages') : null;
    foreach (is_array($ext) ? array_keys($ext) : [] as $slug) {
        $nav = function_exists('flow_ext_page_meta') ? flow_ext_page_meta((string) $slug, 'nav') : null;
        if (is_string($nav) && $nav !== '') {
            $pages[(string) $slug] = $nav;
        }
    }

    return $pages;
}

/** Demogästen i den öppna demon (e-post FLOW_DEMO_OPEN_GUEST_EMAIL) visas som «Demoanvändare» i sidopanelen. */
function flow_chrome_is_demo_guest(): bool
{
    if (!defined('FLOW_DEMO_OPEN_GUEST_EMAIL')) {
        require_once __DIR__ . '/demo_open.php';
    }
    $email = function_exists('flow_auth_identity_email') ? (string) flow_auth_identity_email() : '';

    return $email !== '' && strcasecmp($email, FLOW_DEMO_OPEN_GUEST_EMAIL) === 0;
}

/** Temaknappen sitter i chromen på varje sida, även där app.js inte laddas. */
function flow_theme_boot_html(): string
{
    return <<<'HTML'
<script>
(function () {
  var THEME_COLOR = { dark: '#0b0c0e', light: '#ffffff' };
  function readTheme() {
    var cookie = document.cookie.match(/(?:^|;\s*)flow_theme=(light|dark)/);
    if (cookie) { return cookie[1]; }
    return document.documentElement.classList.contains('theme-dark') ? 'dark' : 'light';
  }
  function applyTheme(theme, persist) {
    var light = theme === 'light';
    var root = document.documentElement;
    root.classList.toggle('theme-light', light);
    root.classList.toggle('theme-dark', !light);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) { meta.setAttribute('content', light ? THEME_COLOR.light : THEME_COLOR.dark); }
    document.querySelectorAll('[data-js="theme-toggle"]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', light ? 'true' : 'false');
    });
    if (persist) {
      document.cookie = 'flow_theme=' + (light ? 'light' : 'dark') + ';path=/;max-age=31536000;samesite=lax';
    }
  }
  window.flowApplyTheme = function () { applyTheme(readTheme(), false); };
  applyTheme(readTheme(), false);
  document.addEventListener('click', function (event) {
    var btn = event.target && event.target.closest ? event.target.closest('[data-js="theme-toggle"]') : null;
    if (!btn) { return; }
    applyTheme(readTheme() === 'light' ? 'dark' : 'light', true);
  });
})();
</script>
HTML;
}

/**
 * Minsta yta så sidan inte ritas som orörd HTML om webbläsaren hinner måla
 * innan tokens.css och app.css. Selektorerna är svagare än sidans egna ark.
 */
function flow_critical_css(): string
{
    return 'html{color-scheme:light}'
        . 'html.theme-dark{color-scheme:dark}'
        . 'html,body{margin:0;background:#fff;color:#1a1f27;font-family:Geist,Inter,system-ui,-apple-system,"Segoe UI",sans-serif;font-size:14px;letter-spacing:-.005em}'
        . 'html.theme-dark,html.theme-dark body{background:#0b0c0e;color:#eef0f3}'
        . 'a{color:inherit;text-decoration:none}'
        . '.tab,.chip{display:inline-flex;align-items:center;min-height:32px;padding:0 12px}'
        . '@media(min-width:920px){body:not(.page-login){padding-left:240px}header.chrome{position:fixed;left:0;top:0;bottom:0;width:240px;background:#eef0f3}}'
        . '.ordrar-list,.ordrar-list>li{list-style:none;margin:0;padding:0}'
        . '.ordrar-row{display:flex;flex-direction:column;align-items:flex-start;gap:6px;padding:14px 16px;color:inherit}'
        . '.ordrar-name,.ordrar-product{display:block}'
        . '.ordrar-filters{display:flex;flex-wrap:wrap;gap:8px}'
        . '.ordrar-filter{display:inline-flex;align-items:center;gap:6px;min-height:32px;padding:0 12px;border:1px solid currentColor;background:transparent;color:inherit;font:inherit}'
        . '[data-flow-wait="dim"]{opacity:.55;pointer-events:none}';
}

function flow_nav_spinner_css(): string
{
    return '.flow-nav-spinner{position:fixed;inset:0;z-index:9999;display:grid;place-items:center;background:color-mix(in oklab,#0b0c0e 55%,transparent);backdrop-filter:blur(2px)}'
        . '.flow-nav-spinner[hidden]{display:none!important}'
        . '.flow-nav-spinner-card{display:inline-flex;align-items:center;gap:12px;padding:14px 18px;border-radius:14px;border:1px solid rgba(255,255,255,.14);background:#1c1c1e;color:#f5f5f7;font:14px/1.3 system-ui,sans-serif;box-shadow:0 10px 40px rgba(0,0,0,.35)}'
        . '.flow-nav-spinner-ring{width:22px;height:22px;border-radius:50%;border:2px solid color-mix(in oklab,currentColor 25%,transparent);border-top-color:currentColor;animation:flow-nav-spin .7s linear infinite;flex:0 0 auto}'
        . '.flow-nav-spinner-cancel{box-sizing:border-box;min-width:44px;min-height:44px;padding:0 12px;border-radius:10px;border:1px solid rgba(255,255,255,.35);background:transparent;color:inherit;font:inherit;cursor:pointer}'
        . '@keyframes flow-nav-spin{to{transform:rotate(360deg)}}'
        . 'html.is-nav-loading,html.is-nav-loading body{cursor:progress}';
}

function flow_nav_spinner_html(string $label): string
{
    $text = trim($label) !== '' ? $label : 'Laddar…';
    return '<div id="flow-nav-spinner" class="flow-nav-spinner" role="status">'
        . '<div class="flow-nav-spinner-card">'
        . '<span class="flow-nav-spinner-ring" aria-hidden="true"></span>'
        . '<span class="flow-nav-spinner-label">' . e($text) . '</span>'
        . '<button type="button" class="flow-nav-spinner-cancel tap44">Avbryt</button>'
        . '</div></div>';
}

function flow_layout_body_classes(string $page): array
{
    $dark = in_array($page, ['reminders', 'reminder', 'purchase'], true);
    $classes = [];
    if ($dark) {
        $classes[] = 'theme-reminders';
    }
    $ownBodyClass = function_exists('flow_ext_page_meta') ? flow_ext_page_meta($page, 'body_class') : null;
    if (is_string($ownBodyClass) && $ownBodyClass !== '') {
        $classes[] = $ownBodyClass;
    }
    if ($page === 'bookings') {
        $classes[] = 'page-bookings';
    }
    if ($page === 'links' || in_array($page, ['sack', 'solkampanj', 'jordtag'], true)) {
        $classes[] = 'page-links';
    }
    if ($page === 'notiser' || $page === 'utskick') {
        $classes[] = 'page-notiser';
    }
    if (in_array($page, ['reminders', 'reminder'], true)) {
        $classes[] = 'page-reminders';
    }
    if ($page === 'purchase') {
        $classes[] = 'page-purchase';
    }
    if ($page === 'ordrar' || $page === 'flode') { // Administrativt flöde ser ut som Ordrar (kopia)
        $classes[] = 'page-ordrar';
    }
    if ($page === 'kontakter') {
        $classes[] = 'page-kontakter';
        $classes[] = 'page-reminders';
        if (!empty($GLOBALS['_FLOW_KONTAKT_DETAIL'])) {
            $classes[] = 'is-detail';
        }
    }
    if ($page === 'notes') {
        $classes[] = 'page-notes';
    }
    if (in_array($page, ['inkorg', 'inkorg-regler'], true)) {
        $classes[] = 'page-inkorg';
    }
    if ($page === 'inkorg-vyer') {
        $classes[] = 'page-inkorg-vyer';
    }
    return $classes;
}

/** GET med X-Flow-Partial: 1 byter bara innehållet. POST och inloggningsgrinden rörs inte. */
function flow_shell_wants_partial(): bool
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return false;
    }
    return (string) ($_SERVER['HTTP_X_FLOW_PARTIAL'] ?? '') === '1';
}

/** @return list<string> */
function flow_page_style_hrefs(string $page): array
{
    $href = static function (string $rel): string {
        return flow_asset_url($rel);
    };
    $out = [
        $href('assets/css/tokens-apple-dark.css'),
        $href('assets/css/tokens.css'),
        $href('assets/css/app.css'),
    ];
    foreach (flow_css_parts('assets/css/app.css') as $part) {
        $out[] = $href($part);
    }
    $out[] = $href('assets/css/flash.css');
    $out[] = $href('assets/css/flow-search.css');
    if ($page === 'purchase' || $page === 'reminders' || $page === 'reminder') {
        $out[] = $href('assets/css/kop.css');
    }
    if (in_array($page, ['reminders', 'reminder', 'kontakter'], true)) {
        $out[] = $href('assets/css/paminnelser.css');
        foreach (flow_css_parts('assets/css/paminnelser.css') as $part) {
            $out[] = $href($part);
        }
    }
    if (in_array($page, ['reminders', 'reminder', 'inkorg', 'inkorg-regler', 'inkorg-vyer', 'inkorg-svar'], true)) {
        $out[] = $href('assets/css/kundkort.css');
    }
    if ($page === 'kontakter') {
        $out[] = $href('assets/css/kontakter.css');
    }
    if ($page === 'bookings') {
        $out[] = $href('assets/css/bokning-sheet.css');
        $out[] = $href('assets/css/kalender.css');
        if (flow_copy_core()) {
            $out[] = $href('assets/css/kalender-smart.css'); // bara kund (tenant ≥ 2)
        }
    }
    if ($page === 'ordrar' || $page === 'flode') {
        $out[] = $href('assets/css/ordrar.css');
        if (!empty($GLOBALS['_FLOW_ORDRAR_V3'])) {
            $out[] = $href('assets/css/ordrar-v3.css');
        }
    }
    if ($page === 'notiser' || $page === 'utskick') {
        $out[] = $href('assets/css/notiser.css');
    }
    if ($page === 'utskick') {
        $out[] = $href('assets/css/utskick-offerter.css');
        if (flow_copy_core()) {
            $out[] = $href('assets/css/utskick-segment.css'); // bara kund (tenant ≥ 2)
        }
    }
    if ($page === 'notes') {
        $out[] = $href('assets/css/notes.css');
        if (flow_copy_core()) {
            $out[] = $href('assets/css/notes-team.css'); // bara kund (tenant ≥ 2)
        }
    }
    if (!empty($GLOBALS['_FLOW_ESIGN_PAGE'])) {
        $out[] = $href('assets/css/esign.css');
    }
    if (in_array($page, ['inkorg', 'inkorg-regler', 'inkorg-vyer', 'inkorg-svar'], true)) {
        $out[] = $href('assets/css/inkorg.css');
        foreach (flow_css_parts('assets/css/inkorg.css') as $part) {
            $out[] = $href($part);
        }
        $out[] = $href('assets/css/inkorg-svar.css');
        $out[] = $href('assets/css/inkorg-vision.css');
    }
    if ($page === 'links') {
        $out[] = $href('assets/css/ovrigt.css');
    }
    if (in_array($page, ['affarer', 'arenden'], true) || ($page === 'reminders' && function_exists('flow_tenant_is_known_customer') && flow_tenant_is_known_customer())) { // reminders: flikremsan Affärer | Påminnelser
        $out[] = $href('assets/css/affarer.css');
    }
    if (in_array($page, ['oversikt', 'attgora'], true)) {
        $out[] = $href('assets/css/dashboard.css');
    }
    return $out;
}

function flow_partial_etag(string $json): string
{
    return '"j' . substr(hash('sha256', $json), 0, 20) . '"';
}

function flow_partial_not_modified(string $etag): bool
{
    $ifNone = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));

    return $ifNone !== '' && hash_equals($etag, $ifNone);
}

/** @param list<string> $extra */
function flow_partial_json_send(string $json, array $extra = []): void
{
    if (function_exists('flow_timing_header')) {
        flow_timing_header();
    }
    $etag = flow_partial_etag($json);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: same-origin');
    header('X-Flow-Partial: 1');
    header('ETag: ' . $etag);
    foreach ($extra as $line) {
        header($line);
    }
    if (flow_partial_not_modified($etag)) {
        http_response_code(304);

        return;
    }
    echo $json;
}

function flow_shell_emit(string $title, string $page, string $body): never
{
    $payload = [
        'ok' => true,
        'title' => flow_brand_title($title),
        'page' => $page,
        'bodyClass' => implode(' ', flow_layout_body_classes($page)),
        'html' => flow_main_body($page, $body),
        'chrome' => flow_chrome_html($page),
        'styles' => flow_page_style_hrefs($page),
        'csrf' => flow_csrf_token(),
    ];
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($payload, $flags);
    if (!is_string($json)) {
        $json = '{"ok":false}';
    }
    if (function_exists('flow_view_cache_store')) {
        flow_view_cache_store($json);
    }
    flow_partial_json_send($json);
    exit;
}

function flow_layout_open(string $title, string $page, ?string $waitLabel = null): void
{
    $title = flow_brand_title($title);
    if (function_exists('flow_timing_header')) {
        flow_timing_header();
    }
    if (!empty($GLOBALS['_FLOW_LAYOUT_OPEN'])) {
        return;
    }
    $GLOBALS['_FLOW_LAYOUT_OPEN'] = true;
    $GLOBALS['_FLOW_LAYOUT_PAGE'] = $page;
    $GLOBALS['_FLOW_LAYOUT_WAIT'] = $waitLabel;
    $csrf = flow_csrf_token();
    $dark = in_array($page, ['reminders', 'reminder', 'purchase'], true);
    $classes = flow_layout_body_classes($page);
    $bodyClass = $classes ? ' class="' . e(implode(' ', $classes)) . '"' : '';
    $themeClass = flow_theme_class();
    $brand = flow_brand();
    $htmlClass = $themeClass . ($waitLabel !== null ? ' is-nav-loading' : '');
    $coldAttr = !empty($GLOBALS['_FLOW_SESSION_FRESH']) ? ' data-flow-cold="1"' : '';
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: private, no-store');
    if ($waitLabel !== null) {
        header('Cache-Control: no-store');
    }
    ?>
<!doctype html>
<html lang="sv" class="<?= e($htmlClass) ?>"<?= $coldAttr ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <?= flow_brand_head_icons_html($themeClass === 'theme-dark' ? '#0b0c0e' : '#ffffff') ?>
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="format-detection" content="telephone=no">
    <meta name="csrf" content="<?= e($csrf) ?>">
    <title><?= e($title) ?></title>
    <style><?= flow_critical_css() ?></style>
    <?php
    $flowPreloadJs = ['assets/js/poll-lock.js', 'assets/js/dirty-guard.js', 'assets/js/shell.js'];
    if (flow_page_needs_app_js($page)) {
        array_splice($flowPreloadJs, 2, 0, ['assets/js/optimistic.js', 'assets/js/app.js']);
    }
    foreach (flow_page_style_hrefs($page) as $styleHref): ?>
    <link rel="preload" href="<?= e($styleHref) ?>" as="style">
    <?php endforeach; ?>
    <?php foreach ($flowPreloadJs as $flowJsRel): ?>
    <link rel="preload" href="<?= e(flow_asset_url($flowJsRel)) ?>" as="script">
    <?php endforeach; ?>
    <?php foreach (flow_page_style_hrefs($page) as $styleHref): ?>
    <link rel="stylesheet" href="<?= e($styleHref) ?>">
    <?php endforeach; ?>
    <?= flow_font_link_tags() ?>

    <script type="application/json" id="flow-asset-v"><?= json_encode(flow_asset_versions(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script type="application/json" id="flow-app-js-pages"><?= json_encode(flow_app_js_pages(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script type="application/json" id="flow-nav-pages"><?= json_encode(flow_nav_pages(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script>
    (function () {
      // Tyst CSRF-förnyelse: POST får alltid aktuell token; vid 419 hämtas ny token och försöker en gång till.
      var of = window.fetch ? window.fetch.bind(window) : null;
      if (!of || window.__flowCsrf) { return; }
      window.__flowCsrf = true;
      var base = <?= json_encode(flow_url('index.php'), JSON_UNESCAPED_SLASHES) ?>;
      function tok() { var m = document.querySelector('meta[name="csrf"]'); return m ? m.getAttribute('content') || '' : ''; }
      function setTok(t) {
        if (!t) { return; }
        var m = document.querySelector('meta[name="csrf"]'); if (m) { m.setAttribute('content', t); }
        document.querySelectorAll('input[name="_csrf"]').forEach(function (i) { i.value = t; });
      }
      function refresh() {
        return of(base + '?p=csrf', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (j) { if (j && j.csrf) { setTok(j.csrf); return j.csrf; } return ''; })
          .catch(function () { return ''; });
      }
      window.flowCsrfRefresh = refresh;
      function same(u) { try { return new URL(u, location.href).origin === location.origin; } catch (e) { return false; } }
      function prep(init, t) {
        var o = Object.assign({}, init || {});
        var h = new Headers(o.headers || {});
        if (t) { h.set('X-CSRF-Token', t); }
        o.headers = h;
        if (t && typeof FormData !== 'undefined' && o.body instanceof FormData && o.body.has('_csrf')) { o.body.set('_csrf', t); }
        if (t && typeof URLSearchParams !== 'undefined' && o.body instanceof URLSearchParams && o.body.has('_csrf')) { o.body.set('_csrf', t); }
        return o;
      }
      window.fetch = function (input, init) {
        var url = typeof input === 'string' ? input : (input && input.url) || '';
        var method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
        if (method !== 'POST' || !same(url) || typeof input !== 'string') { return of(input, init); }
        return of(input, prep(init, tok())).then(function (res) {
          if (res.status !== 419) { return res; }
          return refresh().then(function (t) { return t ? of(input, prep(init, t)) : res; });
        });
      };
      document.addEventListener('submit', function (e) {
        var f = e.target, t = tok();
        if (f && f.querySelectorAll && t) { f.querySelectorAll('input[name="_csrf"]').forEach(function (i) { i.value = t; }); }
      }, true);
      var csrfWait = 15 * 60 * 1000;
      function csrfLeader() {
        if (window.flowPollClaim && !window.flowPollClaim(document.hidden)) { return false; }
        return !document.hidden;
      }
      setInterval(function () { if (csrfLeader()) { window.__flowCsrfAt = Date.now(); refresh(); } }, csrfWait);
      document.addEventListener('visibilitychange', function () {
        if (document.hidden) { return; }
        if ((Date.now() - (window.__flowCsrfAt || 0)) <= csrfWait) { return; }
        if (!csrfLeader()) { return; }
        window.__flowCsrfAt = Date.now();
        refresh();
      });
      window.__flowCsrfAt = Date.now();
    })();
    </script>
    <?php if ($waitLabel !== null): ?>
    <style><?= flow_nav_spinner_css() ?></style>
    <?php endif; ?>
    <?php if ($page === 'ordrar' || $page === 'flode'): ?>
    <style>.ov3 .v3-seg-opt{min-height:44px}.ov3 .v3-seg-opt span{box-sizing:border-box;min-height:44px;display:inline-flex;align-items:center}</style>
    <?php endif; ?>
    <?php if ($dark): ?>
    <script>
    history.scrollRestoration = 'manual';
    if (location.hash.indexOf('#r-') === 0) {
        history.replaceState(null, '', location.pathname + location.search);
    }
    </script>
    <?php endif; ?>
    <script>window.flowKontaktOpen=window.flowKontaktOpen||function(ev){if(ev){if(ev.preventDefault){ev.preventDefault();}if(ev.stopPropagation){ev.stopPropagation();}}var d=document.querySelector("[data-kontakt-skapa]");if(!d||!d.showModal||d.open){return;}var err=d.querySelector("[data-js=\"kontakt-error\"]");if(err){err.hidden=true;err.textContent="";}d.showModal();};</script>
</head>
<body<?= $bodyClass ?>>
    <?php
    if ($waitLabel !== null) {
        echo flow_nav_spinner_html($waitLabel);
        echo str_repeat(' ', 8192);
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}

function flow_layout_close(string $body): void
{
    $page = (string) ($GLOBALS['_FLOW_LAYOUT_PAGE'] ?? 'reminders');
    $waitLabel = $GLOBALS['_FLOW_LAYOUT_WAIT'] ?? null;
    echo flow_chrome_html($page);
    echo '<main class="main">' . flow_main_body($page, $body) . '</main>';
    if (in_array($page, ['inkorg', 'inkorg-regler'], true)) {
        // Samma växande textyta som app.js (data-js="grow-note"), så Inkorgen och Regler
        // inte är beroende av att det stora scriptet hinner dit.
        echo '<script>(function(){function grow(el){if(!el||getComputedStyle(el).display==="none"){return;}el.style.overflowY="hidden";el.style.height="auto";var edge=el.offsetHeight-el.clientHeight;el.style.height=(el.scrollHeight+Math.max(0,edge))+"px";}function all(){document.querySelectorAll("[data-js=\\"grow-note\\"]:not([data-clamp])").forEach(grow);}all();document.querySelectorAll("[data-js=\\"grow-note\\"]:not([data-clamp])").forEach(function(el){if(el._flowInkorgGrow){return;}el._flowInkorgGrow=true;el.addEventListener("input",function(){grow(el);});});window.addEventListener("resize",all);})();</script>';
    }
    echo flow_theme_boot_html();
    echo '<script src="' . e(flow_asset_url('assets/js/poll-lock.js')) . '" defer></script>';
    echo '<script src="' . e(flow_asset_url('assets/js/dirty-guard.js')) . '" defer></script>';
    echo '<script src="' . e(flow_asset_url('assets/js/flow-search.js')) . '" defer></script>';
    if (flow_page_needs_app_js($page)) {
        echo '<script src="' . e(flow_asset_url('assets/js/optimistic.js')) . '" defer></script>';
        echo '<script src="' . e(flow_asset_url('assets/js/app.js')) . '" defer></script>';
        foreach (flow_js_parts('assets/js/app.js') as $flowAppPart) {
            echo '<script src="' . e(flow_asset_url($flowAppPart)) . '" defer></script>';
        }
    }
    echo '<script src="' . e(flow_asset_url('assets/js/shell.js')) . '" defer></script>';
    echo '<script src="' . e(flow_asset_url('assets/js/hjalp.js')) . '" defer></script>';
    if (in_array($page, ['kontakter', 'bookings', 'reminders', 'reminder'], true)) {
        echo '<script src="' . e(flow_asset_url('assets/js/kontakt-skapa.js')) . '" defer></script>';
    }
    if ($page === 'utskick') {
        echo '<script src="' . e(flow_asset_url('assets/js/utskick-offerter.js')) . '" defer></script>';
        if (flow_copy_core()) {
            echo '<script src="' . e(flow_asset_url('assets/js/utskick-segment.js')) . '" defer></script>';
        }
    }
    if ($page === 'affarer') {
        echo '<script src="' . e(flow_asset_url('assets/js/affarer.js')) . '" defer></script>';
    }
    if ($page === 'inkorg') {
        echo '<script src="' . e(flow_asset_url('assets/js/inkorg-swipe.js')) . '" defer></script>';
    }
    if ($waitLabel !== null) {
        echo '<script>document.documentElement.classList.remove("is-nav-loading");var s=document.getElementById("flow-nav-spinner");if(s)s.hidden=true;</script>';
    }
    echo '</body></html>';
    $GLOBALS['_FLOW_LAYOUT_OPEN'] = false;
}

function flow_layout(string $title, string $page, string $body): void
{
    // Titeln översätts en gång: i flow_shell_emit (partial) eller i flow_layout_open (full sida).
    if (flow_shell_wants_partial()) {
        flow_shell_emit($title, $page, $body);
    }
    flow_layout_open($title, $page, null);
    flow_layout_close($body);
}

function flow_flash_text(?string $flash): ?string
{
    if ($flash === null || $flash === '') {
        return null;
    }
    $allowed = ['Sparad.', 'Sparad. Ärendet stängt.', 'Befintlig påminnelse. Ärendet stängt.', 'Klar.', 'Öppen igen.', 'Tid sparad.', 'Knuffad.', 'Flaggad.', 'Avflaggad.', 'Tagg sparad.', 'Tagg borttagen.', 'Bokad.', 'Bokad. Bekräftelsemejl skickat.', 'Bokad. Bekräftelsemejlet gick inte iväg.', 'Uppdaterad.', 'Uppdaterad. Bekräftelsemejl skickat.', 'Uppdaterad. Bekräftelsemejlet gick inte iväg.', 'Avbokad.', 'Påminnelse skapad.', 'Zapier sparad.', 'Ny token sparad.', 'Outlook kopplad.', 'Outlook bortkopplad.', 'Outlook-fel.', 'Mall sparad.', 'Fortnox-order skapad.', 'Faktura skapad.', 'Beställd.', 'Raderad.', 'Skickad.', 'Offerten skickad.', 'Offerten är köad.', 'Offerten ligger redan i kön.', 'Föranmälan skickad.', 'Fullmakt startad.', 'E-signering startad.', 'Utkast skapat.', 'webhook ej konfigurerad', 'Automatik sparad.', 'Instruktionen sparad.', 'Ombokning sparad.', 'Ombokning prövad.', 'Mejlboxar sparade.', 'Filial-synken sparad.', 'Regeln sparad.', 'Regeln är på.', 'Regeln är av.', 'Regeln borttagen.', 'Ordningen sparad.', 'Listan sparad.', 'Listan borttagen.', 'Exemplet borttaget.', 'Massutskick är av.', 'Namnet saknas.', 'Kampanjen finns inte.', 'Länken ska börja med https://.', 'Tiden är ogiltig.', 'För många block.', 'För många kampanjer.', 'Texten är för lång.', 'Inget sparat. Det finns redan en kontakt med samma e-post. Uppgifterna hämtas från den kontakten och ändringar sparas på den. Öppna den, eller spara ändå som egen kontakt.'];
    if (in_array($flash, $allowed, true)) {
        return $flash;
    }
    if (preg_match('/^(?:Bokad|Uppdaterad)\.(?: Bekräftelsemejl skickat\.| Bekräftelsemejlet gick inte iväg\.)?(?: Outlook-synken misslyckades\.)?(?: Samma person är redan bokad då\.)?$/', $flash) === 1) {
        return $flash;
    }
    if ((str_starts_with($flash, 'Offerten skickad.') || str_starts_with($flash, 'Förhandsvisning klar. Inget skickat.'))
        && mb_strlen($flash) <= 400
        && preg_match('/[<>]|https?:|@/u', $flash) !== 1) {
        return $flash;
    }
    // Att göra: påminnelse om signering (E-signering som källa).
    if (in_array($flash, ['Påminnelsen är skickad.', 'Påminnelsen är köad och skickas tidigast om 5 minuter.', 'En påminnelse skickades nyss. Vänta en stund.', 'Alla påminnelser kunde inte skickas.', 'Påminnelsen kunde inte skickas.', 'Bekräfta att påminnelsen ska skickas.'], true)) {
        return $flash;
    }
    // Affärer (Sälj & drift): fasta texter från src/deals/http.php och domain.php.
    if (in_array($flash, ['Affären sparad.', 'Affären borttagen.', 'Steg ändrat.', 'Markerad som förlorad.', 'Affären är öppen igen.', 'Affären är redan i det steget.', 'Anteckningen sparad.', 'Kopplat.', 'Kopplingen borttagen.'], true)) {
        return $flash;
    }
    // Ärenden (Sälj & drift): fasta texter från src/cases/http.php och domain.php.
    if (in_array($flash, ['Ärendet skapat.', 'Ärendet sparat.', 'Ärendet tilldelat.', 'Ärendet borttaget.', 'Svaret sparat.', 'Prioritet ändrad.', 'Status ändrad till Ny.', 'Status ändrad till Öppen.', 'Status ändrad till Väntar på kund.', 'Status ändrad till Löst.', 'Ärendet har redan den statusen.', 'Driftärende skapat.', 'Makrot är kört. Inget svar har skickats.', 'Makrot sparat.', 'Makrot borttaget.'], true)) {
        return $flash;
    }
    if (preg_match('/^Förhandsvisning: \d{1,3} nya, \d{1,3} finns redan\.$/u', $flash) === 1) {
        return $flash;
    }
    if (preg_match('/^\d{1,3} regler inlagda, \d{1,3} fanns redan\.$/', $flash) === 1) {
        return $flash;
    }
    if (str_starts_with($flash, 'Utskick. ') && mb_strlen($flash) <= 160 && preg_match('/[<>@]/u', $flash) !== 1) {
        return $flash;
    }
    return null;
}

function flow_quote_sent_reminder_id(): int
{
    $pam = (int) ($_GET['pam'] ?? 0);
    if ($pam > 0) {
        return $pam;
    }
    $open = (int) ($_GET['open'] ?? 0);
    if ($open > 0) {
        return $open;
    }

    return (int) ($GLOBALS['_FLOW_QUOTE_REMINDER'] ?? 0);
}

function flow_quote_sent_with_reminder(string $url, string $action, string $flash, int $reminderId): string
{
    if ($action !== 'inkorg.send_quote' || !str_starts_with($flash, 'Offerten skickad.') || $reminderId <= 0) {
        return $url;
    }
    if (preg_match('/(?:\?|&)pam=\d+/', $url) === 1) {
        return $url;
    }

    return $url . (str_contains($url, '?') ? '&' : '?') . 'pam=' . $reminderId;
}

function flow_flash_html(?string $flash): string
{
    if (!$flash) {
        return '';
    }
    $inner = e($flash);
    if (str_starts_with($flash, 'Offerten skickad.')) {
        if (!function_exists('flow_reminders_url') && is_file(__DIR__ . '/reminders.php')) {
            require_once __DIR__ . '/reminders.php';
        }
        $id = flow_quote_sent_reminder_id();
        if ($id > 0 && function_exists('flow_reminders_url')) {
            $href = flow_reminders_url(['open' => $id, 'q' => '']);
            $inner .= ' <a class="flash-link" href="' . e($href) . '">Öppna påminnelsen</a>';
        }
    } elseif (str_ends_with($flash, 'Ärendet stängt.')) {
        $tid = trim((string) ($_GET['stangd'] ?? ''));
        if ($tid !== '' && function_exists('flow_csrf_field') && function_exists('flow_url')) {
            $inner .= ' <form class="flash-reopen" method="post" action="' . e(flow_url('index.php?p=inkorg')) . '">'
                . flow_csrf_field()
                . '<input type="hidden" name="action" value="inkorg.thread">'
                . '<input type="hidden" name="thread" value="' . e($tid) . '">'
                . '<input type="hidden" name="status" value="open">'
                . '<button type="submit" class="flash-link">Öppna igen</button>'
                . '</form>';
        }
    }

    return '<p class="flash" role="status">' . $inner . '</p>';
}

function flow_fortnox_repair_link_html(): string
{
    $url = flow_fortnox_repair_url();
    if ($url === '') {
        return '';
    }
    return '<p class="rot-laga-foot"><a href="' . e($url) . '">laga här om trasig</a></p>';
}

function flow_error_html(?string $error): string
{
    if (!$error) {
        return '';
    }
    $html = '<p class="error" role="alert"><span class="error-text">' . e(flow_fortnox_reconnect_text($error)) . '</span>';
    $repairUrl = flow_error_is_fortnox_oauth($error) ? flow_fortnox_repair_url() : '';
    if ($repairUrl !== '') {
        $html .= ' <a class="error-laga" href="' . e($repairUrl) . '">Laga</a>';
    }
    $html .= '</p>';
    return $html;
}

function flow_empty_lines(): array
{
    return [
        'Tomt. Inte ens en lös skruv.',
        'Tystare än i en avstängd central.',
        'Inget att dra kabel till just nu.',
        'Listan är tom. Ta fem.',
        'Inga jobb i den här högen.',
        'Rent. Nästan läskigt.',
        'Inget att bocka av. Ovanligt.',
        'Mer luft än koppar här.',
        'Ingen som väntar. Bilen kan stå.',
        'Tomt. Som en låda utan bits.',
        'Noll på mätaren. Inget att jaga.',
        'Inget rött, inget gult. Bara tyst.',
        'Den här högen har semester.',
        'Ingen som glömt något. Än.',
        'Inget att skruva i. Lägg ifrån dig nyckeln.',
        'Inte ens en jordfelsbrytare som klagar.',
        'Mer damm än jobb.',
        'Inget att åka på. Kaffet hinner bli kallt.',
        'Lugnare än en lördag utan jour.',
        'Inget att släppa. Inget att vinna.',
        'Batteriet är fullt och ingen ringer.',
        'Mer rast än rot just nu.',
        'Tomt. Som en ny dosa.',
        'Inga flaggor. Misstänkt lugnt.',
    ];
}

function flow_empty_line(): string
{
    $lines = flow_empty_lines();
    $count = count($lines);
    $pick = random_int(0, $count - 1);
    $prev = $GLOBALS['_FLOW_EMPTY_LINE'] ?? null;
    if (session_status() === PHP_SESSION_ACTIVE && array_key_exists('_flow_empty_line', $_SESSION)) {
        $prev = $_SESSION['_flow_empty_line'];
    }
    if ($count > 1 && $pick === $prev) {
        $pick = ($pick + random_int(1, $count - 1)) % $count;
    }
    $GLOBALS['_FLOW_EMPTY_LINE'] = $pick;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_flow_empty_line'] = $pick;
    }
    return $lines[$pick];
}

function flow_empty_html(): string
{
    return '<p class="empty">' . e(flow_copy(flow_empty_line(), 'Inget här just nu.')) . '</p>';
}
