<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
if (is_file(__DIR__ . '/flow/jordtag/jordtag.php')) { require_once __DIR__ . '/flow/jordtag/jordtag.php'; }
if (is_file(__DIR__ . '/flow_only.php')) { require_once __DIR__ . '/flow_only.php'; }
function flow_public_links(): array
{
    $links = [
        ['E-signering', flow_url('index.php?p=fullmakter'), false],
        ['Utskick', flow_url('index.php?p=utskick'), false],
        ['Interna anteckningar', flow_url('index.php?p=notes'), false],
        ['Kontakter', flow_url('index.php?p=kontakter'), false],
        ['Hämtning av säck', flow_url('index.php?p=sack'), false],
    ];
    // Kund med egen meny (Flow): «Fel och buggar» för alla inloggade som förut. Kärnans standardmeny: «Felanmälan» för alla,
    // felloggen («Fel och buggar») bara för admin.
    $ownMenu = flow_ext_has('menu_items');
    if ($ownMenu) {
        $links[] = ['Fel och buggar', flow_url('index.php?p=fel'), false];
    } else {
        array_splice($links, 4, 0, [['Felanmälan', flow_url('index.php?p=fel&flik=bugg'), false]]);
        if (function_exists('flow_is_admin') && flow_is_admin()) {
            $links[] = ['Fel och buggar', flow_url('index.php?p=fel'), false];
        }
    }
    if (!flow_ext_catalog_has('sack')) {
        $links = array_values(array_filter($links, static fn (array $item): bool => $item[0] !== 'Hämtning av säck'));
    }
    // Kundens verktygslänkar (katalognyckeln tool_links): [etikett, href, extern, meta]; meta har icon, sub och after.
    $toolLinks = flow_ext('catalog');
    $toolLinks = is_array($toolLinks) && is_callable($toolLinks['tool_links'] ?? null) ? $toolLinks['tool_links']() : [];
    foreach (is_array($toolLinks) ? $toolLinks : [] as $item) {
        if (!is_array($item) || (string) ($item[0] ?? '') === '' || (string) ($item[1] ?? '') === '') {
            continue;
        }
        $links[] = [(string) $item[0], (string) $item[1], !empty($item[2])] + (is_array($item[3] ?? null) ? [3 => $item[3]] : []);
    }
    if (function_exists('flow_jordtag_available') && flow_jordtag_available()) {
        array_splice($links, 5, 0, [['Jordtag - Dokumentation', flow_url('index.php?p=jordtag'), false]]);
    }
    $httpHooks = flow_ext('http_hooks');
    if (function_exists('flow_is_admin') && flow_is_admin() && is_array($httpHooks) && isset($httpHooks['solkampanj.php'])) {
        $links[] = ['Solkampanj', flow_url('solkampanj.php'), false];
    }
    if (function_exists('flow_app_module_on')) {
        $links = array_values(array_filter($links, static function (array $item): bool {
            $href = (string) ($item[1] ?? '');
            return !(str_contains($href, 'p=notes') && !flow_app_module_on('notes'))
                && !(str_contains($href, 'p=fullmakter') && !flow_app_module_on('fullmakter'));
        }));
        // Bara admin ser länken (och därmed kugghjulet). Sidan nås fortfarande via URL för Byt lösenord och MFA (KOM-84).
        if (function_exists('flow_is_admin') && flow_is_admin()) {
            $links[] = ['Inställningar', flow_url('index.php?p=installningar'), false];
        }
    }
    if (function_exists('flow_login_diag_allowed') && flow_login_diag_allowed()) {
        $links[] = ['Användare', flow_url('index.php?p=inloggdiag'), false];
    }
    // Kundens extra länkar (krok ovrigt_links, t.ex. Super Flow Admin i kunder/flowstack/). Behörigheten kontrolleras i kundkoden.
    $extra = flow_ext('ovrigt_links');
    if (is_array($extra)) {
        foreach ($extra as $l) {
            if (is_array($l) && is_string($l[0] ?? null) && is_string($l[1] ?? null)) {
                $links[] = [$l[0], $l[1], (bool) ($l[2] ?? false)];
            }
        }
    }

    return $links;
}

/** @return array<string, array{group:string, icon:string, sub:string}> */
function flow_ovrigt_link_meta(): array
{
    return [
        'E-signering' => ['group' => 'apps', 'icon' => 'pen', 'sub' => 'Avtal & dokument'],
        'Utskick' => ['group' => 'apps', 'icon' => 'mail', 'sub' => 'Nyhetsbrev & kampanjer'],
        'Interna anteckningar' => ['group' => 'apps', 'icon' => 'note', 'sub' => 'Delade teamnotiser'],
        'Kontakter' => ['group' => 'apps', 'icon' => 'people', 'sub' => 'Kunder & leads'],
        'Jordtag - Dokumentation' => ['group' => 'tools', 'icon' => 'bolt', 'sub' => ''],
        'Hämtning av säck' => ['group' => 'tools', 'icon' => 'sack', 'sub' => ''],
        'Solkampanj' => ['group' => 'tools', 'icon' => 'tag', 'sub' => ''],
        'Användare' => ['group' => 'admin', 'icon' => 'user', 'sub' => ''],
        'Felanmälan' => ['group' => 'apps', 'icon' => 'bug', 'sub' => 'Rapportera ett fel'],
        'Kunder' => ['group' => 'admin', 'icon' => 'people', 'sub' => ''],
        'Super Flow Admin' => ['group' => 'admin', 'icon' => 'people', 'sub' => ''],
        'Fel och buggar' => ['group' => 'admin', 'icon' => 'bug', 'sub' => ''],
        'Inställningar' => ['group' => 'admin', 'icon' => 'gear', 'sub' => ''],
    ];
}

/** @return list<string> */
function flow_ovrigt_group_order(string $group): array
{
    $order = [
        'apps' => ['E-signering', 'Utskick', 'Interna anteckningar', 'Kontakter', 'Felanmälan'],
        'tools' => ['Jordtag - Dokumentation', 'Hämtning av säck', 'Solkampanj'],
        'admin' => ['Användare', 'Inställningar', 'Super Flow Admin', 'Kunder', 'Fel och buggar'],
    ];

    return $order[$group] ?? [];
}

function flow_ovrigt_svg(string $name): string
{
    $icons = [
        'mail' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="5.5" width="17" height="13" rx="2.2"/><path d="M4 7.2l8 6 8-6"/></svg>',
        'people' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="2.7"/><path d="M3.8 18.6c.5-2.8 2.6-4.2 5.2-4.2s4.7 1.4 5.2 4.2"/><circle cx="16.6" cy="8.6" r="2.1"/><path d="M15.2 14.5c1.9.3 3.3 1.4 3.9 3.6"/></svg>',
        'pen' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 19.5h4.2L19 9.2 14.8 5 4.5 15.3v4.2z"/><path d="M12.8 7l4.2 4.2"/></svg>',
        'note' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3.8h7.2L19 8.6V19a1.4 1.4 0 0 1-1.4 1.4H7A1.4 1.4 0 0 1 5.6 19V5.2A1.4 1.4 0 0 1 7 3.8z"/><path d="M14 3.8V8.8h5"/><path d="M8.4 12.6h7.2M8.4 16h4.8"/></svg>',
        'clipboard' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="4.6" width="12" height="15" rx="2"/><path d="M9 4.6h6V6.6a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1V4.6z"/><path d="M9 11.2h6M9 14.6h4.5"/></svg>',
        'bolt' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M13.2 2.8 5.4 13.2h5.2l-.8 8 8.6-11.2h-5.4l.2-7.2z"/></svg>',
        'sun' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="3.1"/><path d="M12 3.4v2.1M12 18.5v2.1M3.4 12h2.1M18.5 12h2.1M5.9 5.9l1.5 1.5M16.6 16.6l1.5 1.5M18.1 5.9l-1.5 1.5M7.4 16.6l-1.5 1.5"/></svg>',
        'sack' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5.2 7.2h13.6"/><path d="M9.2 7.2V5.2h5.6v2"/><path d="M7.4 7.2l.7 12.2h7.8l.7-12.2"/><path d="M10 11.2v5.2M14 11.2v5.2"/></svg>',
        'tag' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M4.2 12.2V5h7.2L20 13.6 13.6 20 4.2 12.2z"/><circle cx="8.3" cy="8.3" r="1.15" fill="currentColor" stroke="none"/></svg>',
        'user' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="8" r="3"/><path d="M5.2 19c.8-3.1 3.1-4.7 6.8-4.7s6 1.6 6.8 4.7"/></svg>',
        'bug' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8.2 9.2a3.8 3.8 0 0 1 7.6 0v4.6a3.8 3.8 0 0 1-7.6 0V9.2z"/><path d="M12 5.2V3.6M8 9.4H5.2M18.8 9.4H16M8 14.2H5.2M18.8 14.2H16M9.2 20.2l1.1-2.2M14.8 20.2l-1.1-2.2"/></svg>',
        'gear' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M12 3.5v2.2M12 18.3v2.2M3.5 12h2.2M18.3 12h2.2M6 6l1.5 1.5M16.5 16.5 18 18M18 6l-1.5 1.5M7.5 16.5 6 18"/></svg>',
        'dot' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="3.2"/></svg>',
    ];

    return $icons[$name] ?? $icons['dot'];
}

/**
 * @param list<array{0?:string,1?:string,2?:bool}> $links
 * @return array{apps:list<array>,tools:list<array>,admin:list<array>}
 */
function flow_ovrigt_grouped_links(array $links): array
{
    $byLabel = [];
    foreach ($links as $item) {
        if (!is_array($item)) {
            continue;
        }
        $label = (string) ($item[0] ?? '');
        if ($label === '' || isset($byLabel[$label])) {
            continue;
        }
        $byLabel[$label] = $item;
    }
    $buckets = ['apps' => [], 'tools' => [], 'admin' => []];
    $placed = [];
    foreach (['apps', 'tools', 'admin'] as $group) {
        foreach (flow_ovrigt_group_order($group) as $label) {
            if (!isset($byLabel[$label])) {
                continue;
            }
            $buckets[$group][] = $byLabel[$label];
            $placed[$label] = true;
        }
    }
    foreach ($byLabel as $label => $item) {
        if (isset($placed[$label])) {
            continue;
        }
        if (!is_array($item[3] ?? null)) {
            $buckets['tools'][] = $item;
            continue;
        }
        // Kundens verktygslänk med meta: direkt efter meta.after i Verktyg, annars först i gruppen.
        $pos = 0;
        $after = (string) ($item[3]['after'] ?? '');
        foreach ($buckets['tools'] as $i => $toolItem) {
            if ($after !== '' && (string) ($toolItem[0] ?? '') === $after) {
                $pos = $i + 1;
                break;
            }
        }
        array_splice($buckets['tools'], $pos, 0, [$item]);
    }

    return $buckets;
}

/** Kortet «Demodata» på Övrigt. Laddar src/demo_data.php först när demon är konfigurerad, annars tomt. */
function flow_demo_data_links_card(): string
{
    if (!function_exists('flow_demo_open_config_tenant')) {
        require_once __DIR__ . '/demo_open.php';
    }
    if (flow_demo_open_config_tenant() < 3) {
        return '';
    }
    require_once __DIR__ . '/demo_data.php';

    return flow_demo_data_card_html();
}

/** @param list<array{0?:string,1?:string,2?:bool}> $links */
function flow_ovrigt_layout_html(array $links): string
{
    $groups = flow_ovrigt_grouped_links($links);
    $meta = flow_ovrigt_link_meta();
    $renderAnchor = static function (array $item, string $class) use ($meta): string {
        $label = (string) ($item[0] ?? '');
        $href = (string) ($item[1] ?? '');
        $external = !empty($item[2]);
        $info = is_array($item[3] ?? null) ? $item[3] : ($meta[$label] ?? ['icon' => 'dot', 'sub' => '']);
        $icon = flow_ovrigt_svg((string) ($info['icon'] ?? 'dot'));
        $attrs = ' href="' . e($href) . '"';
        if ($external) {
            $attrs .= ' target="_blank" rel="noopener noreferrer"';
        }
        if ($class === 'ovrigt-app') {
            $sub = (string) ($info['sub'] ?? '');

            return '<a class="ovrigt-app"' . $attrs . '>'
                . '<span class="ovrigt-app-ico is-' . e((string) ($info['icon'] ?? 'dot')) . '" aria-hidden="true">' . $icon . '</span>'
                . '<span class="ovrigt-app-name">' . e($label) . '</span>'
                . '<span class="ovrigt-app-sub">' . e($sub) . '</span>'
                . '</a>';
        }

        return '<a class="ovrigt-row"' . $attrs . '>'
            . '<span class="ovrigt-row-ico is-' . e((string) ($info['icon'] ?? 'dot')) . '" aria-hidden="true">' . $icon . '</span>'
            . '<span class="ovrigt-row-label">' . e($label) . '</span>'
            . '<span class="ovrigt-chev" aria-hidden="true">›</span>'
            . '</a>';
    };

    ob_start();
    ?>
<div class="links-page ovrigt-layout">
    <?php if ($groups['apps'] !== []): ?>
    <section class="ovrigt-apps" aria-labelledby="ovrigt-apps-title">
        <h2 id="ovrigt-apps-title" class="ovrigt-kicker">Appar <span class="ovrigt-count"><?= count($groups['apps']) ?></span></h2>
        <div class="ovrigt-app-grid">
            <?php foreach ($groups['apps'] as $item): ?>
                <?= $renderAnchor($item, 'ovrigt-app') ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php if ($groups['tools'] !== [] || $groups['admin'] !== []): ?>
    <div class="ovrigt-groups">
        <?php if ($groups['tools'] !== []): ?>
        <section class="ovrigt-card" aria-labelledby="ovrigt-tools-title">
            <h2 id="ovrigt-tools-title" class="ovrigt-kicker">Verktyg</h2>
            <ul class="ovrigt-rows">
                <?php foreach ($groups['tools'] as $item): ?>
                    <li><?= $renderAnchor($item, 'ovrigt-row') ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
        <?php if ($groups['admin'] !== []): ?>
        <section class="ovrigt-card" aria-labelledby="ovrigt-admin-title">
            <h2 id="ovrigt-admin-title" class="ovrigt-kicker">Admin</h2>
            <ul class="ovrigt-rows">
                <?php foreach ($groups['admin'] as $item): ?>
                    <li><?= $renderAnchor($item, 'ovrigt-row') ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?= flow_demo_data_links_card() ?>
    <form method="post" action="<?= e(flow_url('index.php')) ?>" class="links-logout ovrigt-logout-form">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="logout">
        <button class="btn btn-danger ovrigt-logout" type="submit">Logga ut från <?= e(function_exists('flow_brand') ? flow_brand()['name'] : 'Flowstack') ?></button>
    </form>
</div>
    <?php

    return (string) ob_get_clean();
}

/**
 * Övrigt som undermeny i sidopanelen (.side-slot, från 920 px): samma länkar, villkor och ordning som Övrigt-sidan.
 * Den valda posten (aktuell sida p=…) är markerad. Ingen egen behörighetslogik: allt kommer ur flow_public_links().
 */
function flow_ovrigt_side_html(string $currentPage): string
{
    $links = flow_public_links();
    $groups = flow_ovrigt_grouped_links($links);
    $meta = flow_ovrigt_link_meta();
    $admin = ['Solkampanj', 'Användare', 'Inställningar', 'Super Flow Admin', 'Kunder'];
    $total = count($groups['apps']) + count($groups['tools']) + count($groups['admin']);
    $h = '<nav class="ovs" aria-label="Övrigt" data-js="ovrigt-side"><div class="ovs-head"><span>Övrigt</span>'
        . ($total > 0 ? '<span class="ovs-badge">' . $total . '</span>' : '') . '</div>';
    foreach (['apps' => 'Appar', 'tools' => 'Verktyg', 'admin' => 'Admin'] as $group => $title) {
        if ($groups[$group] === []) {
            continue;
        }
        $h .= '<div class="ovs-sub">' . e($title) . '</div>';
        foreach ($groups[$group] as $item) {
            $label = (string) ($item[0] ?? '');
            $href = (string) ($item[1] ?? '');
            $external = !empty($item[2]);
            $query = [];
            parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
            $on = !$external && $currentPage !== '' && ((string) ($query['p'] ?? '') === $currentPage
                || ($currentPage === 'solkampanj' && str_contains($href, 'solkampanj.php')));
            $icon = flow_ovrigt_svg((string) ((is_array($item[3] ?? null) ? $item[3] : ($meta[$label] ?? []))['icon'] ?? 'dot'));
            $tag = in_array($label, $admin, true) ? '<span class="ovs-tag">Admin</span>' : '';
            $ext = $external ? '<span class="ovs-ext" aria-label="Öppnas i ny flik">↗</span>' : '';
            $h .= '<a class="ovs-i' . ($on ? ' is-on" aria-current="page' : '') . '" href="' . e($href) . '"'
                . ($external ? ' target="_blank" rel="noopener noreferrer"' : '') . '>'
                . '<span class="ovs-ico" aria-hidden="true">' . $icon . '</span><span class="ovs-t">' . e($label) . '</span>' . $tag . $ext . '</a>';
        }
    }

    return $h . '</nav>';
}

/**
 * Alla appar (meny v1, kunder utan egen menykrok): övriga appar och adminlänkar med nyckel per app.
 * Samma villkor som flow_public_links(); Påminnelser är en vanlig app (modulspärren gäller) och Kontakter är huvudapp (utelämnas).
 * Adminlänkarna (grupp admin) är alltid synliga och kan inte favoritmarkeras eller döljas.
 *
 * @return array{apps:list<array{label:string,href:string,external:bool,key:string,item:array}>,admin:list<array{label:string,href:string,external:bool,key:string,item:array}>}
 */
function flow_apps_for_all(): array
{
    require_once __DIR__ . '/nav_prefs.php';
    if (is_file(__DIR__ . '/flow_only.php')) { require_once __DIR__ . '/flow_only.php'; }
    $links = flow_public_links();
    // Kund med kärnmeny når Sälj & drift via menyn; kund med egen menykrok eller begränsad roll behåller raden här.
    $coreCustomer = function_exists('flow_nav_core_menu') && flow_nav_core_menu() && flow_tenant_is_known_customer();
    if (!$coreCustomer && (!function_exists('flow_app_module_on') || flow_app_module_on('reminders'))) {
        array_unshift($links, [flow_reminders_app_name(), flow_url('index.php?p=reminders'), false, ['icon' => 'clipboard', 'sub' => 'Uppgifter & uppföljning']]);
    }
    $groups = flow_ovrigt_grouped_links($links);
    $row = static fn (array $item): array => [
        'label' => (string) ($item[0] ?? ''),
        'href' => (string) ($item[1] ?? ''),
        'external' => !empty($item[2]),
        'key' => flow_nav_app_key((string) ($item[0] ?? ''), (string) ($item[1] ?? ''), !empty($item[2])),
        'item' => $item,
    ];
    $apps = [];
    foreach (array_merge($groups['apps'], $groups['tools']) as $item) {
        if (($item[0] ?? '') !== 'Kontakter') {
            $apps[] = $row($item);
        }
    }

    return ['apps' => $apps, 'admin' => array_map($row, $groups['admin'])];
}

/** @return list<string> kända app_key för validering av POST nav.pref */
function flow_apps_for_all_keys(): array
{
    return array_column(flow_apps_for_all()['apps'], 'key');
}

/** Sidan Alla appar: stjärna (favorit) och öga (dölj) per app, Admin-sektion utan val. Valen skickas som POST med CSRF. */
function flow_alla_appar_html(): string
{
    $apps = flow_apps_for_all(); // laddar src/nav_prefs.php
    $meta = flow_ovrigt_link_meta();
    $prefs = flow_nav_pref_get();
    $isAdmin = function_exists('flow_is_admin') && flow_is_admin();
    $tenantPrefs = $isAdmin ? flow_nav_pref_tenant_get() : [];
    $btn = static function (string $app, string $field, bool $on, string $scope, string $label, string $icon) : string {
        return '<form method="post" action="' . e(flow_tab_url('links')) . '" class="aa-form">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="nav.pref"><input type="hidden" name="app" value="' . e($app) . '">'
            . '<input type="hidden" name="scope" value="' . e($scope) . '"><input type="hidden" name="' . $field . '" value="' . ($on ? '0' : '1') . '">'
            . '<button type="submit" class="aa-btn' . ($on ? ' is-on' : '') . '" aria-pressed="' . ($on ? 'true' : 'false') . '" aria-label="' . e($label) . '" title="' . e($label) . '">' . $icon . '</button></form>';
    };
    $star = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.5l2.6 5.4 5.9.8-4.3 4.1 1 5.9L12 16.9l-5.2 2.8 1-5.9-4.3-4.1 5.9-.8z"/></svg>';
    $eye = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/></svg>';
    $anchor = static function (array $r) use ($meta): string {
        $info = is_array($r['item'][3] ?? null) ? $r['item'][3] : ($meta[$r['label']] ?? ['icon' => 'dot', 'sub' => '']);
        $ext = $r['external'] ? ' target="_blank" rel="noopener noreferrer"' : '';

        return '<a class="aa-link" href="' . e($r['href']) . '"' . $ext . '><span class="aa-ico" aria-hidden="true">' . flow_ovrigt_svg((string) ($info['icon'] ?? 'dot')) . '</span>'
            . '<span class="aa-name">' . e($r['label']) . '</span><span class="aa-sub">' . e((string) ($info['sub'] ?? '')) . '</span></a>';
    };
    $out = '<div class="links-page aa-page"><h1 class="aa-h1">Alla appar</h1>'
        . '<p class="aa-lead">Stjärnan lägger appen under Favoriter i menyn. Ögat döljer den. Gäller bara dig.</p>'
        . '<section class="aa-sec" aria-labelledby="aa-apps"><h2 id="aa-apps" class="aa-kick">Övriga appar</h2><ul class="aa-list">';
    foreach ($apps['apps'] as $r) {
        $p = $prefs[$r['key']] ?? ['favorite' => false, 'hidden' => false];
        $out .= '<li class="aa-row' . ($p['hidden'] ? ' is-hidden' : '') . '" data-app="' . e($r['key']) . '">' . $anchor($r)
            . '<span class="aa-actions"><span class="aa-lbl">Din meny</span>'
            . $btn($r['key'], 'fav', $p['favorite'], 'me', $p['favorite'] ? 'Ta bort favorit' : 'Favoritmarkera', $star)
            . $btn($r['key'], 'hide', $p['hidden'], 'me', $p['hidden'] ? 'Visa i menyn' : 'Dölj från menyn', $eye)
            . '</span>';
        if ($isAdmin) { // företagets standard, gäller användare utan eget val
            $out .= '<span class="aa-tenant"><span class="aa-tenant-l">Företagets standard</span>'
                . $btn($r['key'], 'fav', !empty($tenantPrefs[$r['key']]['favorite']), 'tenant', 'Favorit för alla', $star)
                . $btn($r['key'], 'hide', !empty($tenantPrefs[$r['key']]['hidden']), 'tenant', 'Dölj för alla', $eye) . '</span>';
        }
        $out .= '</li>';
    }
    $out .= '</ul></section>';
    if ($apps['admin'] !== []) {
        $out .= '<section class="aa-sec" aria-labelledby="aa-admin"><h2 id="aa-admin" class="aa-kick">Admin</h2><ul class="aa-list">';
        foreach ($apps['admin'] as $r) {
            $out .= '<li class="aa-row" data-app="' . e($r['key']) . '">' . $anchor($r) . '<span class="aa-tag ovs-tag">Admin</span><span class="aa-always">Alltid synlig</span></li>';
        }
        $out .= '</ul></section>';
    }

    // Demodata-kortet (återställningsknappen) är ett av demons två undantag. Tomt utanför den öppna demon.
    $demo = flow_demo_data_links_card();
    if ($demo !== '') {
        $out .= '<div class="ovrigt-layout aa-demo">' . $demo . '</div>';
    }

    return $out . '</div>';
}
