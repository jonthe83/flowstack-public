<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Inkorgens utseende är det nya. Env FLOW_INKORG_NEW_DESIGN och config-nyckeln
 * inkorg_new_design läses inte. En gammal data/config.php som fortfarande har
 * nyckeln är ofarlig. Predikaten ligger i inkorg_view_logic.php.
 */

function flow_inkorg_new_design(): bool
{
    return true;
}

function flow_inkorg_new_views(): bool
{
    return function_exists('flow_inkorg_new_views_flag') ? flow_inkorg_new_views_flag() : true;
}

/** @return list<string> */
function flow_inkorg_design_view_ids(): array
{
    $base = ['att-gora', 'vantar', 'klart', 'information', 'skrap', 'alla', 'skrappost'];
    if (function_exists('flow_copy_core') && flow_copy_core()) {
        return array_merge($base, ['mina', 'otilldelade', 'skickade', 'utkast']);
    }

    return $base;
}

function flow_inkorg_design_produkt(string $raw): string
{
    $raw = strtolower(trim($raw));

    return match ($raw) {
        'sol' => 'sol',
        'batteri' => 'batteri',
        'laddbox', 'elbilsladdare' => 'laddbox',
        default => '',
    };
}

function flow_inkorg_design_alder(string $raw): string
{
    $raw = strtolower(trim($raw));

    return in_array($raw, ['1d', '3d', '7d'], true) ? $raw : '';
}

function flow_inkorg_design_ansvarig_norm(string $raw): string
{
    $raw = trim($raw);
    $low = strtolower($raw);
    if (in_array($low, ['mig-produkt', 'mig+produkt', 'mig_produkt'], true)) {
        return 'mig-produkt';
    }
    if (in_array($low, ['mig-ingens', 'mig+ingens', 'mig_ingens'], true)) {
        return 'mig-ingens';
    }
    if (in_array($low, ['mig', 'mina', 'jag'], true)) {
        return 'mig';
    }
    if (in_array($low, ['otilldelad', 'otilldelade', 'ingen'], true)) {
        return 'otilldelad';
    }
    if ($low === '' || in_array($low, ['alla', 'allas'], true)) {
        return 'alla';
    }
    if (function_exists('flow_inkorg_staff')) {
        foreach (flow_inkorg_staff() as $id => $name) {
            if (strcasecmp((string) $id, $raw) === 0) {
                return (string) $id;
            }
        }
    }

    return 'alla';
}

/**
 * Personerna i kundens lista «inbox_mig_ingens_names» (katalogen) är de med Mig + ingens som förval.
 * Förvalet är Mig + ingens. Övriga behåller Mig + min produkt.
 */
function flow_inkorg_design_mig_ingens_person(array $person): bool
{
    if (!function_exists('flow_default_people')) {
        return false;
    }
    $migNames = function_exists('flow_customer_catalog') ? flow_customer_catalog('inbox_mig_ingens_names') : null;
    if (!is_array($migNames) || $migNames === []) {
        return false;
    }
    $id = trim((string) ($person['id'] ?? ''));
    $name = trim((string) ($person['name'] ?? ''));
    foreach (flow_default_people() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $catalogName = trim((string) ($row['name'] ?? ''));
        if (!in_array($catalogName, $migNames, true)) {
            continue;
        }
        $catalogId = trim((string) ($row['id'] ?? ''));
        if ($id !== '' && $catalogId !== '' && strcasecmp($id, $catalogId) === 0) {
            return true;
        }
        if ($name !== '' && strcasecmp($name, $catalogName) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Förval när adressen inte har ett personval.
 * Jonathan L, Elin och Jonathan W får Mig + ingens. Övriga behåller Mig + min produkt.
 * Ett valt värde i adressen går före och ändras inte här.
 */
function flow_inkorg_design_ansvarig_default(): string
{
    $person = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    if (!is_array($person) && function_exists('flow_inkorg_linked_person')) {
        $person = flow_inkorg_linked_person();
    }

    return flow_inkorg_design_ansvarig_default_for(is_array($person) ? $person : null);
}

/**
 * Ansvarig för den aktuella adressen: adressens val först, annars förvalet utifrån ko/scope.
 * Boot och flow_inkorg_view_ansvarig_active() använder samma upplösning, så nyckeln blir densamma före och efter boot.
 */
function flow_inkorg_design_ansvarig_resolve(?string $ansvarigIn): string
{
    if ($ansvarigIn !== null && $ansvarigIn !== '') {
        return flow_inkorg_design_ansvarig_norm($ansvarigIn);
    }
    $koNow = strtolower(trim((string) ($_GET['ko'] ?? '')));
    $viewNow = strtolower(trim((string) ($_GET['view'] ?? $_GET['vy'] ?? '')));
    if ($koNow === 'mina' || $viewNow === 'mina') {
        return 'mig';
    }
    if ($koNow === 'otilldelade' || $viewNow === 'otilldelade') {
        return 'otilldelad';
    }
    if (isset($_GET['scope']) && trim((string) $_GET['scope']) !== '') {
        $scopeRaw = strtolower(trim((string) $_GET['scope']));

        return ($scopeRaw === 'egna' || $scopeRaw === 'mina') ? 'mig-produkt' : 'alla';
    }

    return flow_inkorg_design_ansvarig_default();
}

/** Samma förval för en given person (värmaren kör som tick, inte som personen). */
function flow_inkorg_design_ansvarig_default_for(?array $person): string
{
    if (!is_array($person)) {
        return 'mig-produkt';
    }
    if (flow_inkorg_design_mig_ingens_person($person)) {
        return 'mig-ingens';
    }

    return 'mig-produkt';
}

/**
 * Närmaste nya flik för en gammal vy-adress. Filtret rörs inte.
 *
 * @param array<string, mixed> $get
 */
function flow_inkorg_design_legacy_tab(string $asked, array $get): string
{
    $ko = strtolower(trim((string) ($get['ko'] ?? '')));
    $typ = trim((string) ($get['typ'] ?? ''));

    return match ($asked) {
        'v-inkorg' => 'att-gora',
        'v-information' => 'information',
        'v-historik' => 'klart',
        'v-alla' => $ko === 'parkerade' ? 'vantar' : ($typ === 'Skräp' ? 'skrap' : 'alla'),
        default => $asked,
    };
}

/**
 * Läser den nya adressens parametrar en gång. Listan filtrerar via vypredikaten.
 * $_GET skrivs inte om till gamla mappar, köer eller scope.
 */
function flow_inkorg_design_boot(): void
{
    if (!empty($GLOBALS['_FLOW_INKORG_DESIGN_BOOTED'])) {
        return;
    }
    $GLOBALS['_FLOW_INKORG_DESIGN_BOOTED'] = 1;
    unset($GLOBALS['_FLOW_INKORG_DESIGN_ASSIGNEE']);

    $asked = trim((string) ($_GET['view'] ?? $_GET['vy'] ?? ''));
    $ansvarigIn = array_key_exists('ansvarig', $_GET) ? trim((string) $_GET['ansvarig']) : null;
    $produkt = flow_inkorg_design_produkt((string) ($_GET['produkt'] ?? ''));
    $typ = function_exists('flow_inkorg_type_url') ? flow_inkorg_type_url(trim((string) ($_GET['typ'] ?? ''))) : trim((string) ($_GET['typ'] ?? ''));
    if ($typ !== '' && function_exists('flow_inkorg_type_list') && !in_array($typ, flow_inkorg_type_list(), true)) {
        $typ = '';
    }
    $alder = flow_inkorg_design_alder((string) ($_GET['alder'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $ansvarig = flow_inkorg_design_ansvarig_resolve($ansvarigIn);

    $knownNew = in_array($asked, flow_inkorg_design_view_ids(), true);
    if ($asked === '' || $knownNew) {
        $view = $knownNew ? $asked : 'att-gora';
    } else {
        $view = flow_inkorg_design_legacy_tab($asked, $_GET);
        if (function_exists('flow_inkorg_view_accept_id')) {
            $accepted = flow_inkorg_view_accept_id($asked);
            if (is_string($accepted) && in_array($accepted, flow_inkorg_design_view_ids(), true)) {
                $view = $accepted;
            }
        }
        if (!in_array($view, flow_inkorg_design_view_ids(), true)) {
            $view = 'att-gora';
        }
    }

    $GLOBALS['_FLOW_INKORG_DESIGN_PUBLIC'] = [
        'asked_view' => $asked,
        'view' => $view,
        'ansvarig' => $ansvarig,
        'produkt' => $produkt,
        'typ' => $typ,
        'alder' => $alder,
        'q' => $q,
    ];

}

/** Personfilter ovanpå mappen. Tomt när ansvaret redan ligger i vypredikatet. */
function flow_inkorg_design_assignee_filter(): string
{
    $id = $GLOBALS['_FLOW_INKORG_DESIGN_ASSIGNEE'] ?? '';

    return is_string($id) ? $id : '';
}

/** @return array<string, string> */
function flow_inkorg_design_public(): array
{
    $pub = $GLOBALS['_FLOW_INKORG_DESIGN_PUBLIC'] ?? null;
    if (!is_array($pub)) {
        return [
            'asked_view' => '',
            'view' => 'att-gora',
            'ansvarig' => flow_inkorg_design_ansvarig_default(),
            'produkt' => '',
            'typ' => '',
            'alder' => '',
            'q' => '',
        ];
    }
    $out = [];
    foreach (['asked_view', 'view', 'ansvarig', 'produkt', 'typ', 'alder', 'q'] as $key) {
        $out[$key] = trim((string) ($pub[$key] ?? ''));
    }

    return $out;
}

/** Värdet i JSON-svaret så att klientens view-jämförelse träffar adressen. */
function flow_inkorg_design_json_view(string $legacy): string
{
    $pub = flow_inkorg_design_public();
    $asked = (string) ($pub['asked_view'] ?? '');
    if ($asked !== '') {
        return $asked;
    }
    $tab = (string) ($pub['view'] ?? '');

    return $tab !== '' ? $tab : $legacy;
}

/** Id på den öppna sparade vyn (view=v-…) om den finns bland vyerna, annars tomt. Då styr den filterformulär, sök och länkar. */
function flow_inkorg_design_saved_view(): string
{
    $asked = (string) (flow_inkorg_design_public()['asked_view'] ?? '');
    if ($asked === '' || !function_exists('flow_inkorg_view_is_saved_id') || !function_exists('flow_inkorg_views') || !flow_inkorg_view_is_saved_id($asked)) {
        return '';
    }
    foreach (flow_inkorg_views() as $v) {
        if (is_array($v) && (string) ($v['id'] ?? '') === $asked) {
            return $asked;
        }
    }

    return '';
}

/** Sparad vy döpt efter en person i personalen (namn eller id). Personfiltret ligger i Ansvarig-rullistan, så de visas inte i sidopanelen. */
function flow_inkorg_design_side_person_view(array $view): bool
{
    $name = mb_strtolower(trim((string) ($view['name'] ?? '')));
    if ($name === '' || !function_exists('flow_inkorg_staff')) {
        return false;
    }
    foreach (flow_inkorg_staff() as $id => $pname) {
        if ($name === mb_strtolower(trim((string) $id)) || $name === mb_strtolower(trim((string) $pname))) {
            return true;
        }
    }

    return false;
}

/**
 * Länkar i listan. Null innan boot, då behåller anroparen de gamla nycklarna.
 *
 * @return array<string, string>|null
 */
function flow_inkorg_design_keep(string $box): ?array
{
    if (empty($GLOBALS['_FLOW_INKORG_DESIGN_BOOTED'])) {
        return null;
    }
    $pub = flow_inkorg_design_public();
    $keep = [
        'p' => 'inkorg',
        'box' => $box,
        'view' => flow_inkorg_design_saved_view() ?: (string) ($pub['view'] !== '' ? $pub['view'] : 'att-gora'),
        'ansvarig' => (string) ($pub['ansvarig'] !== '' ? $pub['ansvarig'] : flow_inkorg_design_ansvarig_default()),
    ];
    foreach (['produkt', 'typ', 'alder', 'q'] as $key) {
        if (($pub[$key] ?? '') !== '') {
            $keep[$key] = (string) $pub[$key];
        }
    }
    $konto = trim((string) ($_GET['konto'] ?? ''));
    if ($konto !== '') {
        $keep['konto'] = $konto;
    }

    return $keep;
}

/** @param array<string, string> $over */
function flow_inkorg_design_href(array $over, string $box): string
{
    $base = flow_inkorg_design_keep($box) ?? ['p' => 'inkorg', 'box' => $box, 'view' => 'att-gora', 'ansvarig' => flow_inkorg_design_ansvarig_default()];
    $merged = array_merge($base, $over);
    if (array_key_exists('view', $over)) {
        unset($merged['q']);
    }
    $merged = array_filter($merged, static fn($v) => $v !== '' && $v !== null);

    return flow_url('index.php?' . http_build_query($merged));
}

function flow_inkorg_design_quoted_text(string $raw): string
{
    if (!function_exists('flow_inkorg_quote_start')) {
        return '';
    }
    $raw = str_replace("\r", '', $raw);
    if (strlen($raw) > 20000) {
        $raw = substr($raw, 0, 20000);
    }
    $lines = preg_split("/\n/", $raw) ?: [];
    $at = flow_inkorg_quote_start($lines);
    if ($at >= count($lines)) {
        return '';
    }
    $tail = trim(implode("\n", array_slice($lines, $at, 80)));
    if (mb_strlen($tail) < 8) {
        return '';
    }
    if (mb_strlen($tail) > 4000) {
        $tail = rtrim(mb_substr($tail, 0, 4000));
    }

    return $tail;
}

/**
 * Övre två raderna. Köflikar och mappbrickor ritas inte när den här används.
 *
 * @param array<string, int|string> $counts
 * @param array<string, int|string> $queues
 */
function flow_inkorg_design_bars_html(array $counts, array $queues, string $box, bool $showNewMail, int $total = -1, int $unreadN = 0): string
{
    $pub = flow_inkorg_design_public();
    $view = (string) ($pub['view'] ?? 'att-gora');
    $saved = flow_inkorg_design_saved_view();
    $ansvarig = (string) ($pub['ansvarig'] ?? flow_inkorg_design_ansvarig_default());
    $produkt = (string) ($pub['produkt'] ?? '');
    $typ = (string) ($pub['typ'] ?? '');
    $alder = (string) ($pub['alder'] ?? '');
    $q = (string) ($pub['q'] ?? '');
    $href = static function (array $over) use ($box): string {
        return e(flow_inkorg_design_href($over, $box));
    };
    $count = static function (string $id) use ($counts): string {
        if (!function_exists('flow_inkorg_count_label')) {
            return array_key_exists($id, $counts) ? (string) (int) $counts[$id] : '';
        }
        $label = flow_inkorg_count_label($counts, $id);

        return $label;
    };
    $core = flow_copy_core();
    if ($core) {
        $tabs = [
            'att-gora' => ['Behöver svar', $count('v-inkorg'), ['view' => 'att-gora', 'ansvarig' => 'alla']],
            'mina' => ['Mina', array_key_exists('mina', $queues) ? (string) (int) $queues['mina'] : '', ['view' => 'mina']],
            'otilldelade' => ['Otilldelade', array_key_exists('otilldelade', $queues) ? (string) (int) $queues['otilldelade'] : '', ['view' => 'otilldelade']],
            'vantar' => ['Väntar', array_key_exists('vantar', $counts) ? $count('vantar') : (array_key_exists('parkerade', $queues) ? (string) (int) $queues['parkerade'] : ''), ['view' => 'vantar', 'ansvarig' => 'alla']],
            'skickade' => ['Skickade', '', ['view' => 'skickade', 'ansvarig' => 'alla']],
            'utkast' => ['Utkast', '', ['view' => 'utkast', 'ansvarig' => 'alla']],
        ];
    } else {
        $tabs = [
            'att-gora' => ['Att göra', $count('v-inkorg'), ['view' => 'att-gora']],
            'vantar' => ['Väntar', array_key_exists('vantar', $counts) ? $count('vantar') : (array_key_exists('parkerade', $queues) ? (string) (int) $queues['parkerade'] : ''), ['view' => 'vantar']],
            'klart' => ['Klart', $count('v-historik'), ['view' => 'klart']],
            'information' => ['Information', $count('v-information'), ['view' => 'information']],
        ];
    }
    $moreTabs = '';
    $filterN = 0;
    if ($produkt !== '') {
        $filterN++;
    }
    if ($typ !== '' && $view !== 'skrap') {
        $filterN++;
    }
    if ($alder !== '') {
        $filterN++;
    }
    if (!$core && $ansvarig !== '' && $ansvarig !== flow_inkorg_design_ansvarig_default()) {
        $filterN++;
    }
    $granskaOn = $typ === 'Oklassad';
    $granskaHref = $href(['typ' => $granskaOn ? '' : 'Oklassad', 'id' => '']);
    $html = '<div class="ix-nd-bar">';
    $html .= '<nav class="ix-nd-views" aria-label="Vyer">';
    $countIdMap = [
        'att-gora' => 'v-inkorg', 'vantar' => 'vantar', 'klart' => 'v-historik',
        'information' => 'v-information', 'mina' => 'mina', 'otilldelade' => 'otilldelade',
        'skickade' => 'skickade', 'utkast' => 'utkast',
    ];
    foreach ($tabs as $id => $entry) {
        $on = $saved === '' && $view === $id;
        $tabHref = isset($entry[2]) ? $href(array_merge($entry[2], ['id' => ''])) : $href(['view' => $id, 'id' => '']);
        $link = '<a class="ix-nd-tab' . ($on ? ' is-on' : '') . '" data-ix-view="' . e($id) . '" href="' . $tabHref . '"' . ($on ? ' aria-current="page"' : '') . '>';
        $link .= e($entry[0]);
        $countAttr = isset($countIdMap[$id]) ? ' data-ix-count="' . e($countIdMap[$id]) . '"' : '';
        if ($entry[1] !== '' || $countAttr !== '') {
            $link .= ' <span class="ix-nd-count"' . $countAttr . '>' . e($entry[1]) . '</span>';
        }
        $link .= '</a>';
        $html .= $link;
    }
    $skrapN = array_key_exists('skrap', $counts) ? $count('skrap') : '';
    $allaN = array_key_exists('alla', $counts) ? $count('alla') : '';
    $skrapLink = '<a class="ix-nd-tab' . ($saved === '' && $view === 'skrap' ? ' is-on' : '') . '" data-ix-view="skrap" href="' . $href(['view' => 'skrap', 'id' => '']) . '"' . ($saved === '' && $view === 'skrap' ? ' aria-current="page"' : '') . ($skrapN !== '' ? ' data-ix-n="' . e($skrapN) . '"' : '') . '>Skräp</a>';
    $allaLink = '<a class="ix-nd-tab' . ($saved === '' && $view === 'alla' ? ' is-on' : '') . '" data-ix-view="alla" href="' . $href(['view' => 'alla', 'id' => '']) . '"' . ($saved === '' && $view === 'alla' ? ' aria-current="page"' : '') . ($allaN !== '' ? ' data-ix-n="' . e($allaN) . '"' : '') . '>Alla</a>';
    $postOn = $saved === '' && $view === 'skrappost';
    $postN = array_key_exists('skrappost', $counts) ? $count('skrappost') : '';
    $postLink = '<a class="ix-nd-tab' . ($postOn ? ' is-on' : '') . '" data-ix-view="skrappost" href="' . $href(['view' => 'skrappost', 'id' => '']) . '"' . ($postOn ? ' aria-current="page"' : '') . ($postN !== '' ? ' data-ix-n="' . e($postN) . '"' : '') . '>Skräppost</a>';
    if ($core) {
        $klartLink = '<a class="ix-nd-tab' . ($saved === '' && $view === 'klart' ? ' is-on' : '') . '" data-ix-view="klart" href="' . $href(['view' => 'klart', 'id' => '']) . '">Klart' . ($count('v-historik') !== '' ? ' <span class="ix-nd-count" data-ix-count="v-historik">' . e($count('v-historik')) . '</span>' : '') . '</a>';
        $infoLink = '<a class="ix-nd-tab' . ($saved === '' && $view === 'information' ? ' is-on' : '') . '" data-ix-view="information" href="' . $href(['view' => 'information', 'id' => '']) . '">Information' . ($count('v-information') !== '' ? ' <span class="ix-nd-count" data-ix-count="v-information">' . e($count('v-information')) . '</span>' : '') . '</a>';
        $moreOpen = $saved === '' && in_array($view, ['information', 'skrap', 'skrappost', 'alla', 'klart'], true) ? ' open' : '';
        $html .= '<details class="ix-nd-more"' . $moreOpen . '><summary>Mer ▾</summary>' . $klartLink . $infoLink . $skrapLink . $allaLink . $postLink . '</details>';
    } else {
        $html .= $skrapLink . $allaLink . $postLink;
    }
    $html .= '</nav>';
    $html .= '<!--LH-->';
    $html .= '<details class="crm-gear ix-nd-gear">';
    $html .= '<summary aria-label="Inställningar"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9c.3.6.9 1 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg></summary>';
    $html .= '<div class="crm-gear-menu">';
    if (function_exists('flow_is_admin') && flow_is_admin()) {
        $html .= '<a href="' . e(flow_url('index.php?p=inkorg-regler')) . '">Regler</a>';
    }
    $html .= '<a href="' . e(flow_url('index.php?p=inkorg-vyer')) . '">Vyer och etiketter</a>';
    $html .= '<a href="' . e(flow_url('index.php?p=inkorg-svar')) . '">Färdiga svar <span class="ix-nytt">Nytt</span></a>';
    $html .= '</div></details>';
    $html .= '</div>';
    $html .= '<div class="ix-nd-tools">';
    $html .= '<button type="button" class="ix-nd-filterbtn" data-ix-filter aria-expanded="false" aria-controls="ix-nd-filterform">Filter' . ($filterN > 0 ? ' (' . (int) $filterN . ')' : '') . ($core ? ' ▾' : '') . '</button>';
    $html .= '<a class="ix-nd-chip' . ($granskaOn ? ' is-on' : '') . '" data-ix-granska href="' . $granskaHref . '">⚠ <span data-ix-granska-n></span>att granska</a>';
    $html .= '<form id="ix-nd-filterform" class="ix-nd-filterform" method="get" action="' . e(flow_url('index.php')) . '">';
    $html .= '<input type="hidden" name="p" value="inkorg">';
    $html .= '<input type="hidden" name="box" value="' . e($box) . '">';
    $html .= '<input type="hidden" name="view" value="' . e($saved !== '' ? $saved : $view) . '">';
    $html .= '<input type="hidden" name="q" value="' . e($q) . '">';
    $html .= '<label class="ix-nd-field">Ansvarig <select name="ansvarig" aria-label="Ansvarig" onchange="this.form.submit()">';
    $whoOpts = [
        'mig-ingens' => 'Mig + ingens',
        'mig-produkt' => 'Mig + min produkt',
        'mig' => 'Mig',
        'otilldelad' => 'Otilldelad',
        'alla' => 'Alla',
    ];
    if (function_exists('flow_inkorg_staff')) {
        foreach (flow_inkorg_staff() as $pid => $pname) {
            $whoOpts[(string) $pid] = (string) $pname;
        }
    }
    if (!isset($whoOpts[$ansvarig])) {
        $whoOpts[$ansvarig] = $ansvarig;
    }
    foreach ($whoOpts as $val => $label) {
        $html .= '<option value="' . e((string) $val) . '"' . ($ansvarig === (string) $val ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label class="ix-nd-field">Produkt <select name="produkt" aria-label="Produkt" onchange="this.form.submit()">';
    foreach (['' => 'Alla', 'sol' => 'Sol', 'batteri' => 'Batteri', 'laddbox' => 'Elbilsladdare'] as $val => $label) {
        $html .= '<option value="' . e($val) . '"' . ($produkt === $val ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label class="ix-nd-field">Typ <select name="typ" aria-label="Typ" onchange="this.form.submit()">';
    $html .= '<option value="">Alla</option>';
    if (function_exists('flow_inkorg_type_list')) {
        foreach (flow_inkorg_type_list() as $typeOpt) {
            $shown = $typeOpt === 'Skräp' ? flow_copy('Spam', 'Skräp') : $typeOpt;
            $html .= '<option value="' . e($typeOpt) . '"' . ($typ === $typeOpt ? ' selected' : '') . '>' . e($shown) . '</option>';
        }
    }
    $html .= '</select></label>';
    $html .= '<label class="ix-nd-field">Ålder <select name="alder" aria-label="Ålder" onchange="this.form.submit()">';
    foreach (['' => 'Alla', '1d' => 'Äldre än 1 dag', '3d' => 'Äldre än 3 dagar', '7d' => 'Äldre än 7 dagar'] as $val => $label) {
        $html .= '<option value="' . e($val) . '"' . ($alder === $val ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<button type="button" class="ix-nd-sheet-x" data-ix-filter-close>Stäng</button>';
    $html .= '</form>';
    $searchHtml = '';
    $searchHtml .= '<form class="ix-nd-search" method="get" action="' . e(flow_url('index.php')) . '" role="search">';
    $searchHtml .= '<input type="hidden" name="p" value="inkorg">';
    $searchHtml .= '<input type="hidden" name="box" value="' . e($box) . '">';
    $searchHtml .= '<input type="hidden" name="view" value="' . e($saved !== '' ? $saved : $view) . '">';
    $searchHtml .= '<input type="hidden" name="ansvarig" value="' . e($ansvarig) . '">';
    $searchHtml .= '<input type="hidden" name="produkt" value="' . e($produkt) . '">';
    $searchHtml .= '<input type="hidden" name="typ" value="' . e($typ) . '">';
    $searchHtml .= '<input type="hidden" name="alder" value="' . e($alder) . '">';
    $searchHtml .= '<input type="search" name="q" value="' . e($q) . '" placeholder="Sök namn, adress, text (även Historik)" aria-label="Sök" autocomplete="off">';
    $searchHtml .= '</form>';
    $titles = ['att-gora' => flow_copy('Att göra', 'Behöver svar'), 'vantar' => flow_copy('Väntar', 'Parkerade'), 'klart' => 'Klart', 'information' => 'Information', 'skrap' => 'Skräp', 'skrappost' => 'Skräppost', 'alla' => 'Alla', 'mina' => 'Mina', 'otilldelade' => 'Otilldelade', 'skickade' => 'Skickade', 'utkast' => 'Utkast'];
    $title = $titles[$view] ?? 'Inkorg';
    if ($saved !== '') {
        foreach (flow_inkorg_views() as $sv) {
            if (is_array($sv) && (string) ($sv['id'] ?? '') === $saved) {
                $title = (string) ($sv['name'] ?? $title);
            }
        }
    }
    $sub = $total >= 0 ? $total . ' st · ' . $unreadN . ' olästa' : '';
    $lh = '<div class="ix-nd-lh"><div class="ix-nd-lht"><h2 class="ix-nd-title" data-ix-title>' . e($title) . '</h2><p class="ix-nd-sub" data-ix-sub' . ($total >= 0 ? ' data-total="' . (int) $total . '"' : '') . '>' . e($sub) . '</p></div>';
    $lh .= $searchHtml;
    if ($showNewMail) {
        $lh .= '<button type="button" class="chip chip-primary ix-nd-new" onclick="document.getElementById(\'ix-newcase\').showModal()">Nytt ärende</button>';
    }
    $lh .= '</div>';
    $html = str_replace('<!--LH-->', $lh, $html);
    // Steg 1: kontofilter-chips när kunden har fler än ett mejlkonto
    if ($core && function_exists('flow_inbox_account_filter_html')) {
        $html .= flow_inbox_account_filter_html((string) ($_GET['konto'] ?? ''), $box);
    }
    $html .= '</div>';

    return $html;
}

/** Visas «Nytt ärende»-knappen (sidhuvud och tom lista)? Samma villkor i båda: inte skrivskyddad och en live-bolag att skapa ärende i. */
function flow_inkorg_show_new_case(): bool
{
    return !flow_inkorg_box_readonly() && array_filter(flow_inkorg_compose_companies(), 'flow_inkorg_company_live') !== [];
}

/** Sidopanelens Inkorg-del (docs/design.md): rubrik med olästmärke, fyra mappar, de extra vyerna i grått och inställningar. Samma länkar och räknare som vyraden i sidan, som är vyraden på mobil. */
function flow_inkorg_design_side_html(array $counts, array $queues, string $box, string $vyId, int $unreadN = 0): string
{
    $pub = flow_inkorg_design_public();
    $view = (string) ($pub['view'] ?? 'att-gora');
    $saved = flow_inkorg_design_saved_view();
    $href = static function (array $over) use ($box): string {
        return e(flow_inkorg_design_href($over, $box));
    };
    $count = static function (string $id) use (&$counts): string {
        return function_exists('flow_inkorg_count_label')
            ? flow_inkorg_count_label($counts, $id)
            : (array_key_exists($id, $counts) ? (string) (int) $counts[$id] : '');
    };
    $ico = static function (string $paths): string {
        return '<svg class="ixs-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
    };
    $inboxIco = $ico('<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5h13l3.5 7v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z"/>');
    $hourIco = $ico('<path d="M6 2h12M6 22h12M7 2v4a5 5 0 0 0 2 4l3 2-3 2a5 5 0 0 0-2 4v4M17 2v4a5 5 0 0 1-2 4l-3 2 3 2a5 5 0 0 1 2 4v4"/>');
    $checkIco = $ico('<circle cx="12" cy="12" r="10"/><path d="m8 12 3 3 5-6"/>');
    $infoIco = $ico('<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>');
    $personIco = $ico('<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>');
    $sendIco = $ico('<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>');
    $editIco = $ico('<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>');
    $core = flow_copy_core();
    if ($core) {
        $folders = [
            'att-gora' => ['Behöver svar', $count('v-inkorg'), 'v-inkorg', $inboxIco, ['view' => 'att-gora', 'ansvarig' => 'alla']],
            'mina' => ['Mina', array_key_exists('mina', $queues) ? (string) (int) $queues['mina'] : '', 'mina', $personIco, ['view' => 'mina']],
            'otilldelade' => ['Otilldelade', array_key_exists('otilldelade', $queues) ? (string) (int) $queues['otilldelade'] : '', 'otilldelade', $inboxIco, ['view' => 'otilldelade']],
            'vantar' => ['Parkerade', array_key_exists('vantar', $counts) ? $count('vantar') : (array_key_exists('parkerade', $queues) ? (string) (int) $queues['parkerade'] : ''), 'vantar', $hourIco, ['view' => 'vantar', 'ansvarig' => 'alla']],
            'skickade' => ['Skickade', '', 'skickade', $sendIco, ['view' => 'skickade', 'ansvarig' => 'alla']],
            'utkast' => ['Utkast', '', 'utkast', $editIco, ['view' => 'utkast', 'ansvarig' => 'alla']],
        ];
    } else {
        $folders = [
            'att-gora' => ['Att göra', $count('v-inkorg'), 'v-inkorg', $inboxIco, ['view' => 'att-gora']],
            'vantar' => ['Väntar', array_key_exists('vantar', $counts) ? $count('vantar') : (array_key_exists('parkerade', $queues) ? (string) (int) $queues['parkerade'] : ''), 'vantar', $hourIco, ['view' => 'vantar']],
            'klart' => ['Klart', $count('v-historik'), 'v-historik', $checkIco, ['view' => 'klart']],
            'information' => ['Information', $count('v-information'), 'v-information', $infoIco, ['view' => 'information']],
        ];
    }
    $h = '<nav class="ixs" aria-label="Inkorg" data-ix-side>';
    $h .= '<div class="ixs-head"><span>Inkorg</span>' . ($unreadN > 0 ? '<span class="ixs-badge" aria-label="' . $unreadN . ' olästa">' . $unreadN . '</span>' : '') . '</div>';
    $moreSide = '';
    foreach ($folders as $id => $entry) {
        [$label, $n, $countId, $icon] = $entry;
        $folderHref = isset($entry[4]) ? $href(array_merge($entry[4], ['id' => ''])) : $href(['view' => $id, 'id' => '']);
        $on = $saved === '' && $view === $id;
        $item = '<a class="ixs-i' . ($on ? ' is-on' : '') . '" data-ix-view="' . e($id) . '" href="' . $folderHref . '"' . ($on ? ' aria-current="page"' : '') . '>' . $icon . '<span class="ixs-t">' . e($label) . '</span>';
        if ($n !== '') {
            $item .= '<span class="ixs-n"' . ($countId !== '' ? ' data-ix-count="' . e($countId) . '"' : '') . '>' . e($n) . '</span>';
        }
        $item .= '</a>';
        $h .= $item;
    }
    $folderIcon = $ico('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>');
    $skip = ['v-inkorg', 'v-historik', 'v-information', 'v-vantar'];
    $extra = '';
    if (function_exists('flow_inkorg_views') && function_exists('flow_inkorg_menu_views') && function_exists('flow_inkorg_company_views')) {
        $store = function_exists('flow_inkorg_fast_count_store') && function_exists('flow_inkorg_saved_view_plan_counts') ? flow_inkorg_fast_count_store() : null;
        if ($store instanceof FlowPdoInkorgStore) {
            $counts = flow_inkorg_saved_view_plan_counts($counts, $box, $store, $vyId); // en fråga, samma som counts-svaret
        }
        foreach (flow_inkorg_menu_views(flow_inkorg_company_views(flow_inkorg_views(), $box), $vyId) as $v) {
            $vid = (string) ($v['id'] ?? '');
            if ($vid === '' || in_array($vid, $skip, true) || flow_inkorg_design_side_person_view($v)) {
                continue;
            }
            $on = $vid === $vyId;
            $extra .= '<a class="ixs-i is-extra ix-v' . ($on ? ' is-on" aria-current="page' : '') . '" href="' . $href(['view' => $vid, 'id' => '']) . '">' . $folderIcon . '<span class="ixs-t">' . e((string) ($v['name'] ?? $vid)) . '</span><span class="ixs-n" data-ix-count="' . e($vid) . '">' . e($count($vid)) . '</span></a>';
        }
    }
    $moreItems = ['klart' => 'Klart', 'information' => 'Information', 'skrap' => 'Skräp', 'alla' => 'Alla', 'skrappost' => 'Skräppost'];
    foreach ($moreItems as $id => $label) {
        $on = $saved === '' && $view === $id;
        $n = array_key_exists($id, $counts) ? $count($id) : '';
        $item = '<a class="ixs-i is-extra' . ($on ? ' is-on' : '') . '" data-ix-view="' . e($id) . '" href="' . $href(['view' => $id, 'id' => '']) . '">' . $folderIcon . '<span class="ixs-t">' . e($label) . '</span>';
        if ($n !== '') {
            $item .= '<span class="ixs-n" data-ix-count="' . e($id) . '">' . e($n) . '</span>';
        }
        $item .= '</a>';
        if ($core) {
            $moreSide .= $item;
        } else {
            if ($id !== 'klart' && $id !== 'information') {
                $extra .= $item;
            }
        }
    }
    $h .= $extra;
    if ($core) {
        $moreOpen = $saved === '' && in_array($view, ['klart', 'information', 'skrap', 'alla', 'skrappost'], true) ? ' open' : '';
        $h .= '<details class="ixs-more"' . $moreOpen . '><summary class="ixs-i is-extra"><span class="ixs-t">Mer ▾</span></summary>' . $moreSide . '</details>';
    }
    $h .= '<div class="ixs-head ixs-sub">Inställningar</div>';
    if (function_exists('flow_is_admin') && flow_is_admin()) {
        $h .= '<a class="ixs-i is-extra" href="' . e(flow_url('index.php?p=inkorg-regler')) . '"><span class="ixs-t">Regler</span></a>';
    }
    $h .= '<a class="ixs-i is-extra" href="' . e(flow_url('index.php?p=inkorg-vyer')) . '"><span class="ixs-t">Vyer och etiketter</span></a>';
    $h .= '<a class="ixs-i is-extra" href="' . e(flow_url('index.php?p=inkorg-svar')) . '"><span class="ixs-t">Färdiga svar</span> <span class="ix-nytt">Nytt</span></a>';

    return $h . '</nav>';
}

function flow_inkorg_design_script(): string
{
    return '<script src="' . e(flow_asset_url('assets/js/inkorg-design.js')) . '"></script>';
}
