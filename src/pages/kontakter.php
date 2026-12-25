<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/contacts/ContactsDomain.php';
require_once dirname(__DIR__) . '/contacts/ContactNotes.php'; // daterade anteckningar på kontaktkortet
require_once dirname(__DIR__) . '/kontakter/tidslinje.php';
require_once dirname(__DIR__) . '/kontakt_paste.php';
require_once dirname(__DIR__) . '/crm/CrmView.php'; // CRM-chip (kund ≠ 1)
require_once dirname(__DIR__) . '/crm/CrmRelations.php'; // relationsetiketter (kund ≠ 1)
require_once dirname(__DIR__) . '/crm/CrmList.php'; // relationsfilter och sortering (kund ≠ 1)
require_once dirname(__DIR__) . '/fortnox_kund_generell.php'; // sektionen Fortnox (tom utan Fortnox-appen)
require_once dirname(__DIR__) . '/spiris_kund_generell.php'; // sektionen Spiris (tom utan ansluten Spiris-app)
require_once dirname(__DIR__) . '/kontakter_ikk_dubblett.php'; // «N kontakter ser ut som dubbletter» (kärnkund)
require_once dirname(__DIR__) . '/kontakter/csv_vy.php'; // CSV: knapparna Importera och Exportera, och importdialogen

/** @var FlowStore $store */
$GLOBALS['_FLOW_KONTAKT_T0'] = microtime(true);
$cardIntent = (string) ($_GET['intent'] ?? '') === 'card';
$state = flow_contacts_page_state($store, $cardIntent);
$sok = (string) $state['sok'];
// Omfång: auto/mina/alla/allt. Okänt värde blir auto. Alla och Även stängda byter bolag via länkarna (co=alla).
require_once dirname(__DIR__) . '/search/flow_search_quick.php';
$scopeNow = flow_search_scope(isset($_GET['scope']) ? (string) $_GET['scope'] : null);
$cid = (string) $state['cid'];
$isNew = !empty($state['isNew']);
$filter = (string) $state['filter'];
$officeAll = !empty($state['officeAll']);
$office = $state['office'];
$ktFragment = !empty($state['fragment']);
$view = $state['view'];
// Relation och sortering (kund ≠ 1). $ktRel är av bara när kund 1 eller när relationstabellen saknas: då ritas inget nytt.
$rel = (string) ($state['rel'] ?? '');
$sort = (string) ($state['sort'] ?? 'adress');
$relCounts = is_array($state['relCounts'] ?? null) ? $state['relCounts'] : [];
$relMap = is_array($state['relMap'] ?? null) ? $state['relMap'] : [];
$ktRel = flow_tenant_param() !== 1 && $relCounts !== [];
$ktCore = flow_copy_core(); // tenant >= 2: name first, Apple card
$rows = $view['rows'];
$counts = $view['counts'];
$total = (int) $view['total'];
$cur = $state['cur'];
$show = !empty($state['show']);
$GLOBALS['_FLOW_KONTAKT_DETAIL'] = $show;
$owners = $state['owners'];
$owner1 = $state['owner1'];
$owner2 = $state['owner2'];
$contactSlot = (string) $state['contactSlot'];
$contactOwner = $state['contactOwner'];
if ($cur !== null) {
    flow_kontakt_card_budget_begin(0.7);
    if ($store instanceof FlowPdoStore) {
        flow_pdo_read_budget($store->pdo(), 700);
    }
}
$linkStarted = microtime(true);
$modules = flow_kontakt_module_groups_empty();
$modulePdo = ($cur !== null && $store instanceof FlowPdoStore) ? $store->pdo() : null;
if ($modulePdo instanceof PDO) {
    $modules = flow_kontakt_modules($modulePdo, $cid);
}
if (function_exists('flow_timing_add')) {
    flow_timing_add('kontakt_links', microtime(true) - $linkStarted);
}
$ktThreads = (string) ($_GET['intent'] ?? '') === 'threads' && $cid !== '' && !$isNew;
if ($cur !== null && $store instanceof FlowPdoStore) {
    flow_pdo_read_budget_clear($store->pdo());
}
$post = e(flow_url('index.php?p=kontakter'));
$email = (string) $state['email'];
$email2 = (string) $state['email2'];
$email3 = (string) $state['email3'];
$phone = (string) $state['phone'];
$telHref = preg_replace('/[^\d+]/', '', $phone) ?? '';
$phone2 = (string) $state['phone2'];
$telHref2 = preg_replace('/[^\d+]/', '', $phone2) ?? '';
$ovrigt = (string) $state['ovrigt'];
$vaxelriktare = (string) ($state['vaxelriktare'] ?? '');
$laddbox = (string) ($state['laddbox'] ?? '');
$brandSuggestions = is_array($state['brandSuggestions'] ?? null) ? $state['brandSuggestions'] : [];
$contactCompany = $state['contactCompany'];
// Kärnkund utan bransch-produkter: branschfälten göms, men visas när kontakten redan har ett värde (dolda fält skickas inte, spara rör dem inte).
require_once dirname(__DIR__) . '/ikk_ui.php';
$ktBr = !flow_copy_core() || flow_ikk_bransch_on();
$ktShowFast = $ktBr || trim((string) ($cur['fastighetsbeteckning'] ?? '')) !== '';
// Ägare-kortet visas alltid (Ägare 1 är enda stället för kontaktens namn). Bara personnummerraderna göms när ingen ägare har något.
$ktShowPnr = $ktBr;
foreach ((array) ($cur['owners'] ?? []) as $ktOw) {
    if (is_array($ktOw) && trim((string) ($ktOw['personnummer'] ?? '')) !== '') {
        $ktShowPnr = true;
    }
}
$ktShowBrand = $ktBr || trim($vaxelriktare) !== '' || trim($laddbox) !== '';

$fmtPostal = static function (string $digits): string {
    $digits = preg_replace('/\D+/', '', $digits) ?? '';
    return strlen($digits) === 5 ? substr($digits, 0, 3) . ' ' . substr($digits, 3) : $digits;
};

$ktFilter = flow_contacts_filter_input();
$sv = (string) ($state['sv'] ?? '');
$svFailed = !empty($state['svFailed']);
$last = is_array($state['last'] ?? null) ? $state['last'] : [];
$lastDeferred = !empty($state['lastDeferred']);
$href = static function (array $extra = []) use ($sok, $filter, $office, $officeAll, $rel, $sort, $sv, $ktFilter): string {
    $q = ['p' => 'kontakter', 'co' => $officeAll ? 'alla' : $office];
    if ($sok !== '' && !array_key_exists('q', $extra)) {
        $q['q'] = $sok;
    }
    if ($filter !== 'alla' && !array_key_exists('f', $extra)) {
        $q['f'] = $filter;
    }
    if ($rel !== '' && !array_key_exists('rel', $extra)) {
        $q['rel'] = $rel;
    }
    if ($sort === 'relation' && !array_key_exists('sort', $extra)) {
        $q['sort'] = $sort;
    }
    if ($sv !== '' && !array_key_exists('sv', $extra)) {
        $q['sv'] = $sv;
    }
    foreach (['kf', 'ko', 'kv', 'kj'] as $filterKey) {
        if (!array_key_exists($filterKey, $extra) && ($ktFilter[$filterKey] ?? []) !== []) {
            $q[$filterKey] = $ktFilter[$filterKey];
        }
    }
    foreach ($extra as $key => $value) {
        if ($value === null || $value === '' || $value === false) {
            unset($q[$key]);
            continue;
        }
        $q[$key] = $value;
    }
    return flow_url('index.php?' . http_build_query($q));
};

$listHref = $href(['id' => null, 'ny' => null]);
// Relationsdelarna (kund ≠ 1). Allt tomt för kund 1. En avslutande PHP-tagg äter en radbrytning, därför "\n" i sorteringsfragmentet.
$ktRelTabsHtml = '';
$ktSortHtml = "\n";
$ktSearchHidden = '';
$ktRootAttr = '';
$ktRelMapScript = '';
$ktJsVars = '';
$ktJsUrl = '';
$ktJsMatch = '';
$ktJsRow = '';
if ($ktRel) {
    // JS (kund ≠ 1): relationsfilter, relationskarta och chip per rad. Klientfiltret räknar rad utan post som okänd.
    $ktJsVars = "var relFilter = root.getAttribute('data-rel') || '';\n  var sortMode = root.getAttribute('data-sort') || '';\n"
        . "  var relMap = null;\n  try { var relMapEl = document.getElementById('kt-relmap'); relMap = relMapEl ? JSON.parse(relMapEl.textContent || '{}') : null; } catch (e) { relMap = null; }\n"
        . "  var relNav = root.querySelector('[data-rel-labels]');\n  var relLabels = {};\n  try { relLabels = JSON.parse(relNav ? relNav.getAttribute('data-rel-labels') || '{}' : '{}'); } catch (e) { relLabels = {}; }\n"
        . "  function relOf(id) { return relMap && Object.prototype.hasOwnProperty.call(relMap, id) ? relMap[id] : 'okänd'; }\n"
        . "  function relDecorate(a, id) {\n"
        . "    if (!relMap || !Object.prototype.hasOwnProperty.call(relMap, id)) return;\n"
        . "    a.classList.add('has-rel');\n"
        . "    var box = document.createElement('span');\n    box.className = 'kt-row-text';\n"
        . "    while (a.firstChild) box.appendChild(a.firstChild);\n    a.appendChild(box);\n"
        . "    var chip = document.createElement('span');\n    chip.className = 'crmrel-rel kt-row-rel';\n    chip.setAttribute('data-rel', relMap[id]);\n"
        . "    chip.textContent = relLabels[relMap[id]] || relMap[id];\n    a.appendChild(chip);\n  }\n  ";
    $ktJsUrl = "if (relFilter) url.searchParams.set('rel', relFilter); else url.searchParams.delete('rel');\n    "
        . "if (sortMode === 'relation') url.searchParams.set('sort', sortMode); else url.searchParams.delete('sort');\n    ";
    $ktJsMatch = "if (relFilter && relOf(item.id) !== relFilter) return false;\n    ";
    $ktJsRow = "relDecorate(a, item.id);\n    ";
    $relLabels = [];
    foreach (array_keys(CRM_RELATIONS) as $relKeyName) {
        $relLabels[$relKeyName] = crm_relation_label($relKeyName);
    }
    $relLabelJson = json_encode($relLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    // Kärnkund: en liten växel «Visa: Alla ▾» i stället för relationsflikarna (samma ?rel=-länkar; chip per rad är oförändrad).
    $ktVaxel = flow_copy_core();
    $ktRelTabsHtml = $ktVaxel
        ? '<details class="kt-rel-vaxel" aria-label="Relation" data-rel-labels="' . e((string) $relLabelJson) . '"><summary class="chip">Visa: ' . e($rel === '' ? 'Alla' : $relLabels[$rel] ?? 'Alla') . ' ▾</summary><div class="kt-rel-vaxel-list">'
        : '<nav class="kt-rel-tabs" aria-label="Relation" data-rel-labels="' . e((string) $relLabelJson) . '">';
    foreach (['' => 'Alla'] + $relLabels as $key => $label) {
        $on = $rel === $key;
        $count = $key === '' ? (int) $relCounts['alla'] : (int) ($relCounts[$key] ?? 0);
        $ktRelTabsHtml .= '<a class="' . ($ktVaxel ? ($on ? 'is-on' : '') : 'crmrel-tab' . ($on ? ' is-on' : '')) . '" href="' . e($href(['rel' => $key === '' ? null : $key, 'id' => null, 'ny' => null, 'n' => null])) . '"' . ($on ? ' aria-current="page"' : '') . '>' . e($label) . ' <b>' . $count . '</b></a>';
    }
    $ktRelTabsHtml .= $ktVaxel ? '</div></details>' : '</nav>';
    $sortLabel = match ($sort) { 'relation' => 'Relation', 'namn' => 'Namn A–Ö', default => 'Adress' };
    $sortNext = match ($sort) { 'namn' => 'adress', 'adress' => 'relation', default => 'namn' };
    $ktSortHtml = '<span class="kt-top-sep">·</span><a class="crm-trash-link kt-sort" href="' . e($href(['sort' => $sortNext === 'namn' ? null : $sortNext, 'n' => null])) . '">Sortera: ' . $sortLabel . ' ▾</a>' . "\n";
    $ktSearchHidden = ($rel !== '' ? '<input type="hidden" name="rel" value="' . e($rel) . '">' : '') . ($sort === 'relation' ? '<input type="hidden" name="sort" value="relation">' : '');
    $ktRootAttr = ($rel !== '' ? ' data-rel="' . e($rel) . '"' : '') . ($sort === 'relation' ? ' data-sort="relation"' : '');
    $relOut = array_map(static fn (array $m): string => (string) $m['relation'], $relMap);
    $ktRelMapScript = '<script type="application/json" id="kt-relmap">' . json_encode($relOut, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
}
$searchSvg = '<svg class="crm-search-ico" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.34-4.34"/></svg>';
$emptyText = $sok !== ''
    ? 'Inga träffar för "' . $sok . '"'
    : 'Inga kontakter.';
// Helt tom kontaktlista (b6, bara kund): samma ruta i listan och i detaljen; listan visar då ingen egen tomtext.
$kFirst = flow_copy_core() && (int) $counts['alla'] === 0 && $sok === '';
$kFirstHtml = '<div class="empty-first kt-first" data-kt-first><p><strong>Du har inga kontakter än.</strong></p>'
    . '<p>Här samlas alla du pratar med. Skapa den första, så kan du se historik, påminnelser och ärenden på ett ställe.</p>'
    . '<button type="button" class="chip chip-primary crm-add" onclick="flowKontaktOpen(event)">' . flow_copy('Skapa kontakt', 'Ny kontakt') . '</button></div>';

if ($ktThreads) {
    ob_start();
    $threadOnly = flow_kontakt_module_groups_empty();
    $threadOnly['inkorg'] = $modules['inkorg'];
    if (isset($modules['_totals']['inkorg'])) {
        $threadOnly['_totals']['inkorg'] = $modules['_totals']['inkorg'];
    }
    echo flow_kontakt_modules_html($threadOnly);
    $threadHtml = (string) ob_get_clean();
    if (function_exists('flow_timing_span')) {
        flow_timing_span('kontakt_threads', microtime(true) - ($GLOBALS['_FLOW_KONTAKT_T0'] ?? microtime(true)));
    }
    flow_json(['ok' => true, 'html' => $threadHtml]);
}

// intent=tidslinje: lazy-laddad tidslinje på kontaktkortet.
$ktTidslinje = (string) ($_GET['intent'] ?? '') === 'tidslinje' && $cid !== '' && !$isNew;
if ($ktTidslinje) {
    $tlTyp = flow_kontakt_tidslinje_typ($_GET['typ'] ?? null);
    $tlFore = isset($_GET['fore']) ? (string) $_GET['fore'] : null;
    $pdo = ($store instanceof FlowPdoStore) ? $store->pdo() : null;
    $tlData = $pdo instanceof PDO ? flow_kontakt_tidslinje($pdo, $cid, $tlTyp, $tlFore) : null;
    if ($tlData === null) {
        flow_json(['ok' => false, 'html' => '']);
    }
    flow_json(['ok' => true, 'html' => flow_kontakt_tidslinje_html($tlData, $cid), 'next' => $tlData['next']]);
}

// intent=senast: listan hämtar «Senast i kontakt» efter sidladdningen när ett kort är öppet.
$ktSenast = (string) ($_GET['intent'] ?? '') === 'senast' && isset($_GET['ids']);
if ($ktSenast) {
    $pdo = ($store instanceof FlowPdoStore) ? $store->pdo() : null;
    $lastMap = $pdo instanceof PDO ? flow_kontakt_senast_request($pdo, (string) $_GET['ids']) : [];
    flow_json(['ok' => true, 'last' => $lastMap]);
}

$catalog = [];
$catalogById = [];
$visibleIds = [];
foreach ($rows as $id => $r) {
    $visibleIds[(string) $id] = true;
}
$ktServer = (!empty($view['paged']) || count($view['catalog']) > count($rows) || $sv !== '') ? '1' : '0';
foreach ($view['catalog'] as $item) {
    if (!isset($visibleIds[(string) ($item['id'] ?? '')])) {
        continue;
    }
    $entry = [
        'id' => (string) $item['id'],
        'street' => (string) $item['street'],
        'city' => (string) $item['city'],
        'name' => (string) $item['name'],
        'missing' => !empty($item['missing']),
        'marks' => (string) ($item['marks'] ?? ''),
        'hay' => (string) $item['hay'],
    ];
    $catalog[] = $entry;
    $catalogById[$entry['id']] = $entry;
}

ob_start();
if (!$ktFragment):
?>
<div class="apple-app crm-app kt" data-kt-root data-kt-server="<?= e($ktServer) ?>"<?php if ($ktCore): ?> data-kt-core="1"<?php endif; ?> data-filter="<?= e($filter) ?>" data-current="<?= e($show && !$isNew ? $cid : '') ?>" data-list="<?= e($listHref) ?>" data-page="<?= (int) FLOW_KONTAKT_PAGE ?>"<?= $ktRootAttr ?><?php if ($sv !== ''): ?> data-kt-sv="<?= e($sv) ?>"<?php endif; ?><?php if ($lastDeferred): ?> data-kt-last-defer="1"<?php endif; ?><?php if (!empty($flash)): ?> data-kt-flash="<?= e((string) $flash) ?>"<?php endif; ?>>
    <header class="crm-top">
        <div class="crm-top-text">
            <h1 class="crm-title">Kontakter <span class="crm-section-tag" data-kt-heading><?= (int) $counts['alla'] ?></span></h1>
            <a class="crm-trash-link" href="<?= e(flow_url('index.php?p=kontakter&v=raderade')) ?>"><?= e(flow_copy('Raderade', 'Papperskorg')) ?></a><?= $ktSortHtml ?>        </div>
        <div class="kt-tools">
        <form class="apple-search" method="get" action="<?= e(flow_url('index.php')) ?>" role="search" data-kt-search>
            <input type="hidden" name="p" value="kontakter">
            <input type="hidden" name="co" value="<?= e($officeAll ? 'alla' : (string) $office) ?>">
            <?= $ktSearchHidden ?><?php if ($sv !== ''): ?><input type="hidden" name="sv" value="<?= e($sv) ?>"><?php endif; ?><?php if ($scopeNow !== 'auto'): ?><input type="hidden" name="scope" value="<?= e($scopeNow) ?>"><?php endif; ?>
            <?php foreach (['kf', 'ko', 'kv', 'kj'] as $filterKey) {
                foreach ($ktFilter[$filterKey] as $filterValue) {
                    echo '<input type="hidden" name="' . e($filterKey) . '[]" value="' . e($filterValue) . '">';
                }
            } ?>
            <?php if ($filter !== 'alla'): ?><input type="hidden" name="f" value="<?= e($filter) ?>" data-kt-filter-field><?php else: ?><input type="hidden" name="f" value="" data-kt-filter-field disabled><?php endif; ?>
            <?= $searchSvg ?>
            <div class="apple-search-field">
                <input type="search" name="q" value="<?= e($sok) ?>" placeholder="Sök namn, gata eller ort" autocomplete="off" data-kt-q data-flow-quick-for="kontakter">
                <button class="apple-search-clear" type="button" data-kt-clear aria-label="Rensa sök"<?= $sok === '' ? ' hidden' : '' ?>>×</button>
            </div>
        </form>
        <?php
        // Snabblistan: kontakter i valt bolag med aktivitet (updated_at) senaste 30 dagarna, av redan laddade rader.
        require_once dirname(__DIR__) . '/search/flow_search_quick.php';
        $quickRows = [];
        foreach ($rows as $qid => $qr) {
            if (!is_array($qr)) {
                continue;
            }
            $qc = $catalogById[(string) $qid] ?? [];
            $quickRows[] = ['id' => (string) $qid, 't' => flow_kontakt_row_name($qr), 'r2' => trim(($qc['street'] ?? '') . ' ' . ($qc['city'] ?? '')), 'phone' => flow_kontakt_row_phone($qr), 'href' => $href(['id' => (string) $qid]), 'at' => (string) ($qr['updated_at'] ?? '')];
        }
        echo flow_search_quick_embed('kontakter', 'Kontakter', $quickRows, time());
        // Steg 2: arkiverade (mjukt raderade) kontakter. Auto vid färre än 3 träffar i bolaget, Även stängda alltid (alla bolag).
        $widenRows = [];
        if ($sok !== '' && ($scopeNow === 'allt' || ($scopeNow === 'auto' && count($rows) < FLOW_SEARCH_WIDEN_BELOW))) {
            $wTerms = array_values(array_filter(explode(' ', flow_norm_fold($sok))));
            $wCompany = $scopeNow === 'allt' ? null : flow_normalize_company($office);
            foreach (function_exists('flow_kontakter_list_deleted') ? flow_kontakter_list_deleted(200) : [] as $wDel) {
                $wRow = $wDel['row'];
                if ($wCompany !== null && flow_normalize_company($wRow['company'] ?? null) !== $wCompany) {
                    continue;
                }
                $wCat = flow_kontakt_catalog_row((string) $wDel['id'], $wRow);
                $wHay = (string) ($wCat['hay'] ?? '');
                foreach ($wTerms as $wTerm) {
                    if (strpos($wHay, $wTerm) === false) {
                        continue 2;
                    }
                }
                $widenRows[] = ['id' => (string) $wDel['id'], 'name' => (string) ($wCat['name'] ?? '')];
                if (count($widenRows) >= 8) {
                    break;
                }
            }
        }
        ?>
            <?= flow_kontakter_csv_buttons((int) ($view['total'] ?? 0), $sok, $filter, $rel, $sort, $ktFilter) ?>
            <button type="button" class="chip chip-primary crm-add" onclick="flowKontaktOpen(event)" data-js="kontakt-open"><svg class="kt-ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg><?= e(flow_copy('Skapa kontakt', 'Ny kontakt')) ?></button>
        </div>
    </header>
<?php if (flow_copy_core()): ?><p class="lead kt-lead">Här hittar du alla dina kontakter. Öppna en för att se historik, påminnelser och ärenden.</p><?php endif; ?>
    <?= function_exists('flow_kontakt_create_dialog') ? flow_kontakt_create_dialog('kontakter', !empty($state['openCreate'])) : '' ?>
    <?= flow_kontakter_csv_dialog(flow_kontakter_csv_session()) ?><?= flow_kontakter_csv_script() ?>
    <?php if (!empty($error)): ?><p class="error" role="alert"><?= e((string) $error) ?></p><?php endif; ?>
    <?php if (!empty($flash)): ?><p class="flash" role="status"><?= e((string) $flash) ?></p><?php endif; ?>


    <div class="kt-split">
        <div class="kt-list">
        <?= !$ktFragment && flow_copy_core() ? flow_ikk_dedupe_html((string) ($_GET['dubbletter'] ?? '') === '1') : '' ?>
        <?php if (!$ktCore): ?>
        <div class="smart-grid crm-stats" role="tablist" aria-label="Kontakter">
            <?php
            $chips = [
                'alla' => 'Alla',
                'adress' => 'Med adress',
                'saknas' => 'Saknar adress',
            ];
            foreach ($chips as $key => $label):
                $on = $filter === $key;
                ?>
            <a class="smart-tile<?= $on ? ' is-on' : '' ?>" role="tab" href="<?= e($href(['f' => $key === 'alla' ? null : $key, 'id' => null, 'ny' => null, 'n' => null])) ?>" data-kt-chip="<?= e($key) ?>"<?= $on ? ' aria-selected="true"' : '' ?>>
                <b data-kt-count="<?= e($key) ?>"><?= (int) $counts[$key] ?></b>
                <span><?= e($label) ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
            <?= $ktRelTabsHtml ?>
            <?php if (flow_copy_core()): ?><details class="kt-mer"<?= flow_contacts_filter_active($ktFilter) ? ' open' : '' ?>><summary class="chip">Mer ▾</summary><a class="chip" href="<?= e(flow_url('index.php?p=kontakter&dubbletter=1')) ?>">Dubbletter</a><?php endif; ?>
            <?php
            $filterFields = flow_contacts_filter_fields();
            $filterOps = flow_contacts_filter_ops();
            $filterShown = [];
            $filterN = max(count($ktFilter['kf']), count($ktFilter['ko']), count($ktFilter['kv']));
            for ($filterI = 0; $filterI < $filterN; $filterI++) {
                $filterShown[] = [
                    (string) ($ktFilter['kf'][$filterI] ?? ''),
                    (string) ($ktFilter['ko'][$filterI] ?? 'har'),
                    (string) ($ktFilter['kv'][$filterI] ?? ''),
                ];
            }
            if ($filterShown === []) {
                $filterShown[] = ['', 'har', ''];
            }
            $condRow = static function (string $field, string $op, string $value) use ($filterFields, $filterOps): string {
                $html = '<div class="kt-cond-row" data-kt-cond-row><select name="kf[]" aria-label="Fält"><option value="">Fält</option>';
                foreach ($filterFields as $key => $meta) {
                    $html .= '<option value="' . e($key) . '"' . ($field === $key ? ' selected' : '') . '>' . e($meta['label']) . '</option>';
                }
                $html .= '</select><select name="ko[]" aria-label="Villkor">';
                foreach ($filterOps as $key => $label) {
                    $html .= '<option value="' . e($key) . '"' . ($op === $key ? ' selected' : '') . '>' . e($label) . '</option>';
                }
                $html .= '</select><input type="text" name="kv[]" aria-label="Värde" value="' . e($value) . '">';
                $html .= '<button type="button" class="chip" data-kt-cond-del>Ta bort</button></div>';

                return $html;
            };
            $condJoin = static function (string $join): string {
                return '<label class="kt-cond-join" data-kt-cond-join><select name="kj[]" aria-label="Koppling"><option value="och"' . ($join !== 'eller' ? ' selected' : '') . '>och</option><option value="eller"' . ($join === 'eller' ? ' selected' : '') . '>eller</option></select></label>';
            };
            ?>
            <form class="kt-cond" method="get" action="<?= e(flow_url('index.php')) ?>" data-kt-cond>
                <input type="hidden" name="p" value="kontakter">
                <input type="hidden" name="co" value="<?= e($officeAll ? 'alla' : (string) $office) ?>">
                <?php if ($sok !== ''): ?><input type="hidden" name="q" value="<?= e($sok) ?>"><?php endif; ?>
                <?php if ($filter !== 'alla'): ?><input type="hidden" name="f" value="<?= e($filter) ?>"><?php endif; ?>
                <?= $ktSearchHidden ?><?php if ($sv !== ''): ?><input type="hidden" name="sv" value="<?= e($sv) ?>"><?php endif; ?><?php if ($scopeNow !== 'auto'): ?><input type="hidden" name="scope" value="<?= e($scopeNow) ?>"><?php endif; ?>
                <div data-kt-cond-rows>
                    <?php foreach ($filterShown as $filterI => $filterRow) {
                        if ($filterI > 0) {
                            echo $condJoin((string) ($ktFilter['kj'][$filterI - 1] ?? 'och'));
                        }
                        echo $condRow($filterRow[0], $filterRow[1], $filterRow[2]);
                    } ?>
                </div>
                <div class="kt-cond-actions">
                    <button type="button" class="chip" data-kt-cond-add>Lägg till</button>
                    <button type="submit" class="chip chip-primary">Filtrera</button>
                </div>
            </form>
            <template id="kt-cond-row"><?= $condRow('', 'har', '') ?></template>
            <template id="kt-cond-join"><?= $condJoin('och') ?></template>
            <script>
            (function () {
                var form = document.querySelector('[data-kt-cond]');
                if (!form) return;
                var box = form.querySelector('[data-kt-cond-rows]');
                var rowTpl = document.getElementById('kt-cond-row');
                var joinTpl = document.getElementById('kt-cond-join');
                function dropJoin(row) {
                    var prev = row.previousElementSibling;
                    var next = row.nextElementSibling;
                    if (prev && prev.hasAttribute('data-kt-cond-join')) prev.remove();
                    else if (next && next.hasAttribute('data-kt-cond-join')) next.remove();
                    row.remove();
                }
                form.querySelector('[data-kt-cond-add]').addEventListener('click', function () {
                    if (box.querySelector('[data-kt-cond-row]')) box.appendChild(joinTpl.content.cloneNode(true));
                    box.appendChild(rowTpl.content.cloneNode(true));
                });
                box.addEventListener('click', function (event) {
                    var btn = event.target.closest('[data-kt-cond-del]');
                    if (!btn) return;
                    var row = btn.closest('[data-kt-cond-row]');
                    if (row) dropJoin(row);
                });
                form.addEventListener('submit', function () {
                    box.querySelectorAll('[data-kt-cond-row]').forEach(function (row) {
                        var field = row.querySelector('[name="kf[]"]');
                        var value = row.querySelector('[name="kv[]"]');
                        if ((field && field.value) || (value && String(value.value).trim())) return;
                        dropJoin(row);
                    });
                });
            })();
            </script>
            <?php if (flow_copy_core()): ?></details><?php endif; ?>
            <?php
            $svKeys = flow_kontakter_snabbval_keys();
            $svLabels = ['affar' => 'Har öppen affär', 'tyst30' => 'Inte hörts av på 30 dagar'];
            if ($svKeys !== []):
            ?>
            <nav class="kt-sv" aria-label="Snabbval" data-kt-sv>
                <a class="chip<?= $sv === '' ? ' is-on' : '' ?>" href="<?= e($href(['sv' => null, 'id' => null, 'ny' => null, 'n' => null])) ?>">Alla</a>
                <?php if ($ktRel): ?>
                <a class="chip<?= $rel === 'kund' && $sv === '' ? ' is-on' : '' ?>" href="<?= e($href(['rel' => 'kund', 'sv' => null, 'id' => null, 'ny' => null, 'n' => null])) ?>">Kunder</a>
                <a class="chip<?= $rel === 'lead' && $sv === '' ? ' is-on' : '' ?>" href="<?= e($href(['rel' => 'lead', 'sv' => null, 'id' => null, 'ny' => null, 'n' => null])) ?>">Leads</a>
                <?php endif; ?>
                <?php foreach ($svKeys as $svKey): ?>
                <a class="chip<?= $sv === $svKey ? ' is-on' : '' ?>" href="<?= e($href(['sv' => $svKey, 'id' => null, 'ny' => null, 'n' => null])) ?>"><?= e($svLabels[$svKey] ?? $svKey) ?><?= $sv === $svKey ? ' <b>' . $total . '</b>' : '' ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($svFailed): ?><p class="kt-sv-warn muted">Snabbvalet kunde inte köras.</p><?php endif; ?>
            <?php endif; ?>
            <?php if ($sok !== ''): ?>
            <nav class="flow-scope-chips" aria-label="Omfång för sökningen" data-js="flow-scope" data-flow-scope-key="kontakter">
                <?php foreach (['auto' => ['Auto', $href(['scope' => 'auto'])], 'mina' => ['Mina', $href(['scope' => 'mina'])], 'alla' => ['Alla', $href(['scope' => 'alla', 'co' => 'alla'])], 'allt' => ['Även stängda', $href(['scope' => 'allt', 'co' => 'alla'])]] as $sKey => [$sLabel, $sHref]): ?>
                    <a class="chip<?= $scopeNow === $sKey ? ' is-on' : '' ?>" data-scope="<?= e($sKey) ?>" aria-current="<?= $scopeNow === $sKey ? 'true' : 'false' ?>" href="<?= e($sHref) ?>"><?= e($sLabel) ?></a>
                <?php endforeach; ?>
            </nav>
            <?php endif; ?>
            <p class="empty" data-kt-empty<?= $total > 0 || $kFirst ? ' hidden' : '' ?>><?= e($emptyText) ?></p>
<?php if ($kFirst): echo $kFirstHtml; endif; ?>
            <ul class="list apple-list" data-kt-list>
                <?php foreach ($rows as $id => $r):
                    if (!is_array($r)) {
                        continue;
                    }
                    $listed = $catalogById[(string) $id] ?? null;
                    if (is_array($listed)) {
                        $street = (string) $listed['street'];
                        $city = (string) $listed['city'];
                        $who = (string) $listed['name'];
                        $marks = (string) $listed['marks'];
                    } else {
                        $shown = flow_kontakt_display_place($r);
                        $street = $shown['street'];
                        $city = $shown['city'];
                        $who = flow_kontakt_list_name($r);
                        $marks = flow_kontakt_list_marks($r, $who);
                    }
                    $on = (string) $id === $cid && !$isNew;
                    $relKey = (string) ($relMap[(string) $id]['relation'] ?? 'okänd');
                    $ktRowLead = $ktRel ? '<span class="kt-row-text">' : '';
                    $ktRowTail = $ktRel ? '</span><span class="crmrel-rel kt-row-rel" data-rel="' . e($relKey) . '">' . e(crm_relation_label($relKey)) . '</span>' : '';
                    if ($ktCore):
                        // Name first for customers: name as main line, street/city below
                        $rowEmail = flow_kontakt_row_email($r);
                        $rowPhone = flow_kontakt_row_phone($r);
                        $mainLine = $who !== '' ? $who : ($rowEmail !== '' ? $rowEmail : ($rowPhone !== '' ? $rowPhone : 'Kontakt'));
                        $sub = implode(' · ', array_filter([$street, $city, $marks], static fn (string $part): bool => $part !== ''));
                    else:
                        $sub = implode(' · ', array_filter([$who, $city, $marks], static fn (string $part): bool => $part !== ''));
                    endif;
                    ?>
                <li class="item<?= $on ? ' is-on' : '' ?>" data-id="<?= e((string) $id) ?>">
                    <a class="item-main<?= $ktRel ? ' has-rel' : '' ?>" href="<?= e($href(['id' => (string) $id, 'ny' => null])) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
                        <?= $ktRowLead ?><?php if ($ktCore): ?>
                        <p class="item-shut-addr"><?= e($mainLine) ?></p>
                        <?php elseif ($street === ''): ?>
                        <p class="item-shut-addr"><em class="item-note">Adress saknas</em></p>
                        <?php else: ?>
                        <p class="item-shut-addr"><?= e($street) ?></p>
                        <?php endif; ?>
                        <?php if ($sub !== ''): ?><p class="item-shut-name"><?= e($sub) ?></p><?php endif; ?>
                        <?php $rowLast = $last[(string) $id] ?? null; $rowLastText = $rowLast !== null ? flow_kontakt_senast_text($rowLast) : null; ?>
                        <?php if ($rowLastText !== null): ?><p class="kt-senast<?= $rowLastText['red'] ? ' is-red' : '' ?>">Senast: <?= e($rowLastText['text']) ?></p><?php endif; ?>
                    <?= $ktRowTail ?></a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($widenRows !== []): ?>
            <div class="flow-widen" data-widen="kontakter">
                <p class="crm-search-fallback">Hittade inte exakt det du letade efter – kanske hjälper någon av dessa?</p>
                <ul class="list apple-list">
                    <?php foreach ($widenRows as $wRow): ?>
                    <li class="item"><a class="item-main" href="<?= e(flow_url('index.php?p=kontakter&v=raderade')) ?>"><?= e($wRow['name'] !== '' ? $wRow['name'] : 'Kontakt') ?></a> <span class="flow-step3-tag">Arkiverad</span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
            <?php if ($sok !== '' && $total === 0 && $widenRows === []): ?>
            <div class="flow-step3-box" data-flow-step3="kontakter" data-q="<?= e($sok) ?>"></div>
            <?php endif; ?>
            <?php if ($view['next'] !== null): ?>
            <a class="crm-more" href="<?= e($href(['n' => (int) $view['next'] + (!empty($state['filterActive']) ? FLOW_KONTAKT_PAGE * 5 : FLOW_KONTAKT_PAGE), 'id' => $cid !== '' ? $cid : null])) ?>" data-kt-more>Visa fler</a>
            <?php else: ?>
            <a class="crm-more" href="<?= e($listHref) ?>" data-kt-more hidden>Visa fler</a>
            <?php endif; ?>
        </div>
<?php endif; ?>
        <div class="kt-detail">
            <?php if (!$show): ?>
<?php if ($kFirst): echo $kFirstHtml; else: ?>
            <article class="card"><p class="muted">Välj en kontakt i listan.</p></article>
<?php endif; ?>
            <?php else: ?>
            <a class="back kt-back" href="<?= e($listHref) ?>"><?= e(flow_copy('← Tillbaka', '← Tillbaka till listan')) ?></a>
            <div class="kt-dth">
            <div class="kt-dth-text">
            <?php
            $listedCur = ($cur && isset($catalogById[$cid])) ? $catalogById[$cid] : null;
            if (is_array($listedCur)) {
                $headingPlace = ['street' => (string) $listedCur['street'], 'city' => (string) $listedCur['city']];
                $headingMarks = (string) $listedCur['marks'];
            } else {
                $headingPlace = $cur ? flow_kontakt_display_place($cur) : ['street' => '', 'city' => ''];
                $headingMarks = $cur ? flow_kontakt_list_marks($cur) : '';
            }
            $headingAddr = trim(implode(', ', array_filter([$headingPlace['street'], $headingPlace['city']])));
            $headingName = trim((string) ($owner1['name'] ?? ''));
            if ($ktCore && $cur) {
                // Name first for customers
                $headingEmail = flow_kontakt_row_email($cur);
                $headingPhone = flow_kontakt_row_phone($cur);
                $heading = $headingName !== '' ? $headingName : ($headingEmail !== '' ? $headingEmail : ($headingPhone !== '' ? $headingPhone : 'Kontakt'));
                $headingSub = $headingAddr;
            } else {
                $heading = $cur ? ($headingAddr !== '' ? $headingAddr : ($headingName !== '' ? $headingName : 'Kontakt')) : 'Ny kontakt';
                $headingSub = $headingName;
            }
            ?>
            <h2 class="crm-section-title"><?= e($heading) ?><?php if ($headingMarks !== ''): ?> <span class="muted"><?= e($headingMarks) ?></span><?php endif; ?></h2><?php if ($cur && $store instanceof FlowPdoStore): ?><?= crm_card_chip_html($store->pdo(), flow_tenant_param(), $cid) ?><?php endif; ?>

            <?php if ($cur): ?><p class="kt-sub"<?= $headingSub !== '' ? '' : ' hidden' ?>><?= e($headingSub) ?></p><?php endif; ?>
            </div>
            <?php if ($cur && $ktCore): ?>
            <div class="kt-actions">
                <?php if ($phone !== '' && $telHref !== ''): ?><a class="kt-action" href="tel:<?= e($telHref) ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg><span>Ring</span></a><?php endif; ?>
                <?php if ($phone !== ''): ?><a class="kt-action" href="sms:<?= e($telHref) ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span>SMS</span></a><?php endif; ?>
                <?php if ($email !== ''): ?><a class="kt-action" href="mailto:<?= e($email) ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg><span>Mejla</span></a><?php endif; ?>
                <?php $mapAddr = trim($headingPlace['street'] . ', ' . ($cur['postal_code'] ?? '') . ' ' . ($cur['city'] ?? ''), ', '); ?>
                <?php if (trim($headingPlace['street']) !== ''): ?><a class="kt-action" href="https://maps.google.com/?q=<?= e(urlencode($mapAddr)) ?>" target="_blank" rel="noopener"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg><span>Karta</span></a><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($cur): ?>
            <?php
            $ktRemCompany = flow_normalize_company($contactCompany) ?? flow_selected_company();
            $ktRemWho = flow_reminder_who_me_name($ktRemCompany) ?? '';
            $ktRemNames = flow_company_names($ktRemCompany);
            ?>
            <p class="kt-reminder-open"><button type="button" class="kt-btn-line" data-kt-reminder><svg class="kt-ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>Skapa påminnelse</button></p>
            <?php endif; ?>
            <?php $ktNewCaseUrl = flow_kundkort_newcase_url((string) $cid, (string) $contactCompany); ?>
            <?php if ($ktNewCaseUrl !== ''): ?>
            <p class="kt-reminder-open"><a class="kt-btn-line" href="<?= e($ktNewCaseUrl) ?>">Nytt ärende</a></p>
            <?php endif; ?>
            <?php if ($cur && flow_esign_links_on() && flow_app_module_on('fullmakter')): ?>
            <p class="kt-reminder-open"><a class="kt-btn-line" href="<?= e(flow_url('index.php?' . http_build_query(['p' => 'fullmakter', 'kontakt' => (string) $cid]))) ?>">Skicka för signering</a></p>
            <?php endif; ?>
            </div>
            <?php if ($cur): ?>
            <dialog class="reminder-create" id="kt-reminder">
                <form class="reminder-create-form" method="post" action="<?= e(flow_url('index.php?p=reminders')) ?>">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="reminder.create">
                    <input type="hidden" name="ui" value="1">
                    <input type="hidden" name="from_contact" value="1">
                    <input type="hidden" name="contact_id" value="<?= e($cid) ?>">
                    <input type="hidden" name="company" value="<?= e($ktRemCompany) ?>">
                    <h2>Skapa påminnelse</h2>
                    <p class="reminder-create-label">Produkt</p>
                    <div class="chips" role="radiogroup" aria-label="Produkt">
                        <?php foreach (flow_reminder_product_labels() as $code => $label): ?>
                        <label class="chip-opt"><input type="radio" name="product" value="<?= e((string) $code) ?>"<?= $code === 'okand' ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <p class="reminder-create-label">Ansvarig</p>
                    <div class="chips" role="radiogroup" aria-label="Ansvarig">
                        <?php foreach ($ktRemNames as $name): ?>
                        <label class="chip-opt"><input type="radio" name="who" value="<?= e($name) ?>"<?= $ktRemWho !== '' && strcasecmp($ktRemWho, $name) === 0 ? ' checked' : '' ?>><span><?= e($name) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <label class="field"><span>Datum</span>
                        <input type="date" name="due_at" aria-label="Datum">
                    </label>
                    <label class="field"><span>Anteckning</span>
                        <textarea name="notes" rows="2" placeholder="Anteckning"></textarea>
                    </label>
                    <div class="reminder-create-foot">
                        <button type="button" class="reminder-create-cancel" data-kt-reminder-close>Avbryt</button>
                        <button type="submit" class="reminder-create-save">Spara</button>
                    </div>
                </form>
            </dialog>
            <?php endif; ?>
            <?php if ($cur && $ktCore): ?>
            <article class="card kt-read" data-kt-read>
                <dl class="kt-read-fields">
                    <?php
                    $readFields = [];
                    $owner1Name = trim((string) ($owner1['name'] ?? ''));
                    $owner2Name = trim((string) ($owner2['name'] ?? ''));
                    if ($owner1Name !== '') { $readFields[] = ['Namn', $owner1Name]; }
                    if ($owner2Name !== '') { $readFields[] = ['Namn 2', $owner2Name]; }
                    $readStreet = trim((string) ($cur['street'] ?? ''));
                    $readPostal = $fmtPostal((string) ($cur['postal_code'] ?? ''));
                    $readCity = flow_kontakt_city_name((string) ($cur['city'] ?? ''));
                    $readAddr = trim(implode(', ', array_filter([$readStreet, trim($readPostal . ' ' . $readCity)])));
                    if ($readAddr !== '') { $readFields[] = ['Adress', $readAddr]; }
                    if ($phone !== '') { $readFields[] = ['Mobil', $phone]; }
                    if ($phone2 !== '') { $readFields[] = ['Mobil 2', $phone2]; }
                    if ($email !== '') { $readFields[] = ['E-post', $email]; }
                    if ($email2 !== '') { $readFields[] = ['E-post 2', $email2]; }
                    if ($email3 !== '') { $readFields[] = ['E-post 3', $email3]; }
                    foreach ($readFields as [$rLabel, $rValue]): ?>
                    <div class="kt-read-row"><dt><?= e($rLabel) ?></dt><dd><?= e($rValue) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <button type="button" class="chip kt-read-edit" data-kt-edit>Redigera</button>
            </article>
            <?php endif; ?>
            <form class="reminder-create kt-form<?= ($cur && $ktCore) ? ' kt-form-hidden' : '' ?>" method="post" action="<?= $post ?>" data-kt-form>
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="kontakter.save">
                <input type="hidden" name="id" value="<?= e($cur ? $cid : '') ?>">
                <input type="hidden" name="company" value="<?= e($contactCompany) ?>">

                <article class="card">
                    <h3 class="crm-section-title">Adress</h3>
                    <div class="kt-card">
                    <label class="field"><span>Gata och nummer</span>
                        <input name="street" value="<?= e((string) ($cur['street'] ?? '')) ?>" maxlength="200"<?= $ktCore ? '' : ' required' ?> autocomplete="street-address">
                    </label>
                    <label class="field"><span>Postnummer</span>
                        <input name="postal_code" value="<?= e($fmtPostal((string) ($cur['postal_code'] ?? ''))) ?>" inputmode="numeric" maxlength="6" autocomplete="postal-code">
                    </label>
                    <label class="field"><span>Ort</span>
                        <input name="city" value="<?= e(flow_kontakt_city_name((string) ($cur['city'] ?? ''))) ?>" maxlength="80" autocomplete="address-level2">
                    </label>
                    <?php if ($ktShowFast): ?>
                    <label class="field"><span>Fastighetsbeteckning</span>
                        <input name="fastighetsbeteckning" value="<?= e((string) ($cur['fastighetsbeteckning'] ?? '')) ?>" maxlength="120">
                    </label>
                    <?php endif; ?>
                </div>
                </article>

                <?php if ($cur): ?>
                <?php
                require_once dirname(__DIR__) . '/kontakter_omsattning.php';
                $omsattning = flow_omsattning_for_contact($cur);
                ?>
                <article class="card" title="<?= e($omsattning['title']) ?>">
                    <h3 class="crm-section-title">Omsättning <span class="muted">(exkl. moms)</span></h3>
                    <div class="kt-card">
                    <p class="kt-omsattning" title="<?= e($omsattning['title']) ?>"><?= e($omsattning['text']) ?></p>
                    <?php if ($omsattning['split'] !== ''): ?>
                    <p class="muted kt-omsattning-split"><?= e($omsattning['split']) ?></p>
                    <?php endif; ?>
                </div>
                </article>
                <?php endif; ?>

                <article class="card">
                    <h3 class="crm-section-title"><?= e($ktCore ? 'Namn' : 'Ägare') ?></h3>
                    <div class="kt-card">
                    <label class="field"><span><?= e($ktCore ? 'Namn' : 'Ägare 1') ?></span>
                        <input name="owner_name_1" value="<?= e((string) ($owner1['name'] ?? '')) ?>" maxlength="120" autocomplete="name">
                    </label>
                    <?php if ($ktShowPnr): ?>
                    <label class="field"><span>Personnummer</span>
                        <span class="pnr">
                            <input id="owner_pnr_1" name="owner_pnr_1" value="<?= e(flow_kontakt_pnr_mask((string) ($owner1['personnummer'] ?? ''))) ?>" autocomplete="off" inputmode="numeric" maxlength="20">
                            <?php if (trim((string) ($owner1['personnummer'] ?? '')) !== ''): ?>
                            <button class="btn btn-ghost" type="button" data-reveal="1" data-slot="1">Visa</button>
                            <?php endif; ?>
                        </span>
                    </label>
                    <?php endif; ?>
                    <label class="field"><span><?= e($ktCore ? 'Namn 2' : 'Ägare 2') ?></span>
                        <input name="owner_name_2" value="<?= e((string) ($owner2['name'] ?? '')) ?>" maxlength="120" autocomplete="name">
                    </label>
                    <?php if ($ktShowPnr): ?>
                    <label class="field"><span>Personnummer</span>
                        <span class="pnr">
                            <input name="owner_pnr_2" value="<?= e(flow_kontakt_pnr_mask((string) ($owner2['personnummer'] ?? ''))) ?>" autocomplete="off" inputmode="numeric" maxlength="20">
                            <?php if (trim((string) ($owner2['personnummer'] ?? '')) !== ''): ?>
                            <button class="btn btn-ghost" type="button" data-reveal="1" data-slot="2">Visa</button>
                            <?php endif; ?>
                        </span>
                    </label>
                    <?php endif; ?>
                    <div class="field kt-field-row">
                        <p class="reminder-create-label">Kontaktperson</p>
                        <div class="chips" role="radiogroup" aria-label="Kontaktperson">
                            <label class="chip-opt"><input type="radio" name="contact_person" value="1" <?= $contactSlot === '1' ? 'checked' : '' ?>><span><?= e($ktCore ? 'Namn 1' : 'Ägare 1') ?></span></label>
                            <label class="chip-opt"><input type="radio" name="contact_person" value="2" <?= $contactSlot === '2' ? 'checked' : '' ?>><span><?= e($ktCore ? 'Namn 2' : 'Ägare 2') ?></span></label>
                        </div>
                    </div>
                </div>
                </article>

                <article class="card">
                    <h3 class="crm-section-title">Kontakt</h3>
                    <div class="kt-card">
                    <label class="field kt-channel"><span>Mobil</span>
                        <?php if ($phone !== '' && $telHref !== ''): ?><a class="contact-digits" href="tel:<?= e($telHref) ?>"><?= e($phone) ?></a><?php endif; ?>
                        <input name="phone" type="tel" inputmode="tel" value="<?= e($phone) ?>" maxlength="32" autocomplete="tel" aria-label="Mobil">
                    </label>
                    <label class="field kt-channel"><span>Mobil 2</span>
                        <?php if ($phone2 !== '' && $telHref2 !== ''): ?><a class="contact-digits" href="tel:<?= e($telHref2) ?>"><?= e($phone2) ?></a><?php endif; ?>
                        <input name="phone2" type="tel" inputmode="tel" value="<?= e($phone2) ?>" maxlength="32" autocomplete="off" aria-label="Mobil 2">
                    </label>
                    <label class="field kt-channel"><span>E-post</span>
                        <?php if ($email !== ''): ?><a class="contact-mail" href="mailto:<?= e($email) ?>"><?= e($email) ?></a><?php endif; ?>
                        <input name="email" type="email" value="<?= e($email) ?>" maxlength="191" autocomplete="email" inputmode="email" aria-label="E-post">
                    </label>
                    <label class="field kt-channel"><span>E-post 2</span>
                        <?php if ($email2 !== ''): ?><a class="contact-mail" href="mailto:<?= e($email2) ?>"><?= e($email2) ?></a><?php endif; ?>
                        <input name="email2" type="email" value="<?= e($email2) ?>" maxlength="191" autocomplete="off" inputmode="email" aria-label="E-post 2">
                    </label>
                    <label class="field kt-channel"><span>E-post 3</span>
                        <?php if ($email3 !== ''): ?><a class="contact-mail" href="mailto:<?= e($email3) ?>"><?= e($email3) ?></a><?php endif; ?>
                        <input name="email3" type="email" value="<?= e($email3) ?>" maxlength="191" autocomplete="off" inputmode="email" aria-label="E-post 3">
                    </label>
                </div>
                </article>

                <?= flow_fortnox_contact_section_html($cur, $cid) ?><?= flow_spiris_contact_section_html($cur, $cid) ?><article class="card kt-g-ovrigt">
                    <h3 class="crm-section-title">Övrigt</h3>
                    <div class="kt-card">
                    <?php if ($ktShowBrand): ?>
                    <?php foreach (['vaxelriktare' => ['Växelriktare', $vaxelriktare], 'laddbox' => ['Laddbox', $laddbox]] as $brandKey => [$brandLabel, $brandValue]):
                        $brandListId = 'kt-brand-' . $brandKey;
                        $brandList = is_array($brandSuggestions[$brandKey] ?? null) ? $brandSuggestions[$brandKey] : [];
                    ?>
                    <label class="field"><span><?= e($brandLabel) ?></span>
                        <input name="<?= e($brandKey) ?>" value="<?= e($brandValue) ?>" maxlength="100" list="<?= e($brandListId) ?>" autocomplete="off" aria-label="<?= e($brandLabel) ?>">
                    </label>
                    <datalist id="<?= e($brandListId) ?>">
                        <?php foreach ($brandList as $brandOption): ?>
                        <option value="<?= e((string) $brandOption) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <?php endforeach; ?>
                    <?php endif; ?>
                    <label class="field"><span>Övrigt</span>
                        <textarea name="ovrigt" aria-label="Övrigt" rows="4" maxlength="4000"><?= e($ovrigt) ?></textarea>
                    </label>
                </div>
                </article>
                <?php
                $history = array_values(array_filter(preg_split("/\r\n|\n|\r/", $ovrigt) ?: [], static fn(string $line): bool => trim($line) !== ''));
                $historyMore = count($history) > 12;
                if ($historyMore) {
                    $history = array_slice($history, 0, 12);
                }
                if ($history !== []): ?>
                <article class="card">
                    <h3 class="crm-section-title">Historik</h3>
                    <div class="kt-card">
                    <ul class="list">
                        <?php foreach ($history as $line): ?>
                        <li><?= e($line) ?></li>
                        <?php endforeach; ?>
                        <?php if ($historyMore): ?><li class="muted">Fler rader ligger i Övrigt.</li><?php endif; ?>
                    </ul>
                </div>
                </article>
                <?php endif; ?>

                <p class="muted" data-pnr-status hidden></p>
                <div class="kt-save">
                    <button class="btn" type="submit">Spara</button>
                    <p class="kt-save-status" data-kt-save-status role="status"></p>
                </div>
            </form><?= flow_fortnox_contact_form_html($cur, $cid) ?><?= flow_spiris_contact_form_html($cur, $cid) ?>


            <?php if ($cur): ?>
            <?php $tlDefault = $ktCore; ?>
            <nav class="kt-tabs" aria-label="Flikar">
                <button class="kt-tab<?= !$tlDefault ? ' is-on' : '' ?>" data-kt-tab="uppgifter">Uppgifter</button>
                <button class="kt-tab<?= $tlDefault ? ' is-on' : '' ?>" data-kt-tab="tidslinje">Tidslinje</button>
            </nav>
            <div data-kt-tab-pane="uppgifter"<?= $tlDefault ? ' hidden' : '' ?>>
            <?= flow_kontakt_notes_html($cid, flow_url('index.php?p=kontakter')) ?>
            <?php if (flow_copy_core()) { require_once dirname(__DIR__) . '/notes_store.php'; echo flow_notes_contact_html($cid); } ?>
            <?= flow_kontakt_modules_html($modules) ?>
            </div>
            <div data-kt-tab-pane="tidslinje"<?= !$tlDefault ? ' hidden' : '' ?>
                <div class="kt-tl-box" data-kt-tl="<?= e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $cid, 'intent' => 'tidslinje']))) ?>">
                    <p class="muted">Laddar tidslinje…</p>
                </div>
            </div>
            <form class="kt-delete" method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort kontakten?')">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="kontakter.delete">
                <input type="hidden" name="id" value="<?= e($cid) ?>">
                <button class="ix-btn is-danger" type="submit">Ta bort kontakt</button>
            </form>
            <?php endif; ?>
            <?php endif; ?>
        </div>
<?php if (!$ktFragment): ?>
    </div>
</div>
<?= $ktRelMapScript ?><script type="application/json" id="kt-catalog"><?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(function () {
  var root = document.querySelector('[data-kt-root]');
  var SAVE_MS = 2500;
  var saveNoteTimer = 0;
  function ktSaveNote(text, isErr) {
    var note = root ? root.querySelector('[data-kt-save-status]') : null;
    if (!note) return;
    note.textContent = text || '';
    note.classList.toggle('is-err', !!isErr);
    window.clearTimeout(saveNoteTimer);
    if (!text) return;
    if (note.scrollIntoView) {
      try { note.scrollIntoView({ block: 'nearest', inline: 'nearest' }); } catch (e) { /* äldre webbläsare */ }
    }
    saveNoteTimer = window.setTimeout(function () {
      note.textContent = '';
      note.classList.remove('is-err');
    }, SAVE_MS);
  }
  if (root) {
    var flashText = root.getAttribute('data-kt-flash') || '';
    if (flashText) {
      ktSaveNote(flashText, false);
      try {
        var flashUrl = new URL(location.href);
        if (flashUrl.searchParams.has('flash')) {
          flashUrl.searchParams.delete('flash');
          history.replaceState(null, '', flashUrl.pathname + flashUrl.search + flashUrl.hash);
        }
      } catch (e) { /* adressen får behålla flash */ }
    }
  }
  if (root && root.getAttribute('data-kt-rows') !== '1') {
    root.setAttribute('data-kt-rows', '1');
    // Bakåt efter vår pushState: ladda om så att listan och URL:en hänger ihop.
    var ktPushed = false;
    window.addEventListener('popstate', function () { if (ktPushed && window.matchMedia('(max-width: 768px)').matches) location.reload(); });
    root.addEventListener('click', function (event) {
      var a = event.target && event.target.closest ? event.target.closest('a.item-main') : null;
      if (!a || !root.contains(a)) return;
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (a.target && a.target !== '_self') return;
      event.preventDefault();
      event.stopPropagation();
      if (!a.href) return;
      var cardUrl = new URL(a.href, location.href);
      cardUrl.searchParams.set('intent', 'card');
      var list = root.querySelector('[data-kt-list]');
      if (list) {
        list.querySelectorAll('.item.is-on').forEach(function (el) { el.classList.remove('is-on'); });
        var item = a.closest('.item');
        if (item) item.classList.add('is-on');
      }
      fetch(cardUrl.toString(), {
        credentials: 'same-origin',
        headers: { Accept: 'application/json, text/html' }
      }).then(function (res) { return res.json(); }).then(function (data) {
        var detail = root.querySelector('.kt-detail');
        if (!detail || !data || !data.ok || !data.html) {
          location.assign(a.href);
          return;
        }
        detail.outerHTML = data.html;
        // Mobil-CSS döljer .kt-detail utan is-detail (samma som full sidladdning på id=…).
        document.body.classList.add('is-detail');
        if (window.matchMedia('(max-width: 768px)').matches) window.scrollTo(0, 0);
        try { history.pushState(null, '', a.href); ktPushed = true; } catch (e) { /* adressen får stå */ }
        if (window.flowKontaktBindCard) window.flowKontaktBindCard();
      }).catch(function () {
        location.assign(a.href);
      });
    });
  }
  var catalogEl = document.getElementById('kt-catalog');
  if (!root || !catalogEl) return;
  var catalog = [];
  try { catalog = JSON.parse(catalogEl.textContent || '[]'); } catch (e) { catalog = []; }
  var list = root.querySelector('[data-kt-list]');
  var empty = root.querySelector('[data-kt-empty]');
  var input = root.querySelector('[data-kt-q]');
  var clearBtn = root.querySelector('[data-kt-clear]');
  var more = root.querySelector('[data-kt-more]');
  var form = root.querySelector('[data-kt-search]');
  var pageSize = parseInt(root.getAttribute('data-page') || '80', 10) || 80;
  var filter = root.getAttribute('data-filter') || 'alla';
  var current = root.getAttribute('data-current') || '';
  var copyCore = !!(root && root.getAttribute('data-kt-core'));
  <?= $ktJsVars ?>var serverList = root.getAttribute('data-kt-server') === '1';
  function serverGo(url) {
    var dest = url.pathname + url.search;
    if (window.flowShell) {
      var link = document.createElement('a');
      link.href = dest;
      /* KOM-140: ingen klass item-main – Kontakters klickhanterare för kortrader (mobil, #1401) tog annars
         den syntetiska länken som ett kortklick, hämtade intent=card och föll tillbaka på full sidladdning.
         Läggs på document.body, inte root: om skalet redan bytt ut main (användaren skrev medan förra
         sökningen hämtades) är root bortkopplad, och klick på en bortkopplad länk blir full sidladdning
         som tar fokus från sökrutan. */
      link.hidden = true;
      link.setAttribute('aria-hidden', 'true');
      document.body.appendChild(link);
      link.click();
      link.remove();
      return;
    }
    location.assign(dest);
  }
  var shown = list ? list.querySelectorAll('.item').length : 0;
  var timer = 0;

  window.addEventListener('keydown', function (event) {
    if (!input || event.target !== input) return;
    if (event.metaKey || event.ctrlKey || event.altKey || event.isComposing) return;
    var key = event.key || '';
    if (key === 'Enter' || key === 'Escape' || key === 'Tab' || key.length !== 1) return;
    event.stopPropagation();
  }, true);

  function fold(value) {
    return String(value || '').toLowerCase()
      .replace(/[åäáà]/g, 'a')
      .replace(/[öø]/g, 'o')
      .replace(/æ/g, 'ae')
      .replace(/[éè]/g, 'e')
      .replace(/ü/g, 'u')
      .replace(/\s+/g, ' ')
      .trim();
  }

  function listUrl() {
    var url = new URL(root.getAttribute('data-list') || location.href, location.href);
    var q = input ? String(input.value || '').trim() : '';
    if (q) url.searchParams.set('q', q); else url.searchParams.delete('q');
    if (filter && filter !== 'alla') url.searchParams.set('f', filter); else url.searchParams.delete('f');
    <?= $ktJsUrl ?>var svNow = root.getAttribute('data-kt-sv') || '';
    if (svNow) url.searchParams.set('sv', svNow); else url.searchParams.delete('sv');
    url.searchParams.delete('n');
    url.searchParams.delete('ny');
    url.searchParams.delete('id');
    return url;
  }

  function itemHref(id) {
    var url = listUrl();
    url.searchParams.set('id', id);
    return url.pathname + url.search;
  }

  function matches(item, q) {
    <?= $ktJsMatch ?>if (q && fold(item.id) === q) return true;
    if (filter === 'adress' && item.missing) return false;
    if (filter === 'saknas' && !item.missing) return false;
    if (!q) return true;
    var hay = String(item.hay || '');
    var words = q.split(/\s+/).filter(Boolean);
    if (words.length <= 1) {
      var tight = q.replace(/ /g, '');
      return hay.indexOf(q) !== -1 || (tight !== '' && hay.indexOf(tight) !== -1);
    }
    for (var i = 0; i < words.length; i++) {
      if (hay.indexOf(words[i]) === -1) return false;
    }
    return true;
  }

  function filtered() {
    var q = fold(input ? input.value : '');
    return catalog.filter(function (item) { return matches(item, q); });
  }

  function paintRow(item) {
    var li = document.createElement('li');
    li.className = 'item' + (item.id === current ? ' is-on' : '');
    li.setAttribute('data-id', item.id);
    var a = document.createElement('a');
    a.className = 'item-main';
    a.href = itemHref(item.id);
    if (item.id === current) a.setAttribute('aria-current', 'true');
    var addr = document.createElement('p');
    addr.className = 'item-shut-addr';
    if (copyCore) {
      addr.textContent = item.name || 'Kontakt';
    } else if (item.missing || !item.street) {
      var em = document.createElement('em');
      em.className = 'item-note';
      em.textContent = 'Adress saknas';
      addr.appendChild(em);
    } else {
      addr.textContent = item.street;
    }
    a.appendChild(addr);
    var sub = copyCore
      ? [item.street || '', item.city || '', item.marks || ''].filter(Boolean).join(' · ')
      : [item.name || '', item.city || '', item.marks || ''].filter(Boolean).join(' · ');
    if (sub) {
      var name = document.createElement('p');
      name.className = 'item-shut-name';
      name.textContent = sub;
      a.appendChild(name);
    }
    <?= $ktJsRow ?>li.appendChild(a);
    return li;
  }

  function paint(reset) {
    if (!list) return;
    var q = fold(input ? input.value : '');
    if (!serverList && /^kt_[a-z0-9]+$/.test(q) && !catalog.some(function (item) { return fold(item.id) === q; })) {
      var url = listUrl();
      location.assign(url.pathname + url.search);
      return;
    }
    var rows = filtered();
    if (reset) shown = Math.min(pageSize, rows.length);
    else shown = Math.min(Math.max(shown, pageSize), rows.length);
    list.replaceChildren.apply(list, rows.slice(0, shown).map(paintRow));
    if (empty) {
      var q = input ? String(input.value || '').trim() : '';
      empty.hidden = rows.length > 0<?= flow_copy_core() ? " || (!q && !!root.querySelector('[data-kt-first]'))" : '' ?>;
      empty.textContent = q ? 'Inga träffar för "' + q + '"' : 'Inga kontakter.';
    }
    if (more) {
      var rest = rows.length > shown;
      more.hidden = !rest;
      if (rest) {
        var url = listUrl();
        url.searchParams.set('n', String(shown + pageSize));
        if (current) url.searchParams.set('id', current);
        more.href = url.pathname + url.search;
      }
    }
    if (clearBtn && input) clearBtn.hidden = String(input.value || '').trim() === '';
    var field = form ? form.querySelector('[data-kt-filter-field]') : null;
    if (field) {
      if (filter === 'alla') field.disabled = true;
      else { field.disabled = false; field.value = filter; }
    }
  }

  function syncUrl() {
    if (!window.history || !history.replaceState) return;
    var url = listUrl();
    if (current) url.searchParams.set('id', current);
    history.replaceState(null, '', url.pathname + url.search);
  }

  if (form && input) {
    form.addEventListener('submit', function (event) {
      if (serverList) return;
      event.preventDefault();
      window.clearTimeout(timer);
      paint(true);
      syncUrl();
    });
    input.addEventListener('input', function () {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        if (clearBtn) clearBtn.hidden = String(input.value || '').trim() === '';
        if (serverList) {
          var url = listUrl();
          if (current) url.searchParams.set('id', current);
          if (window.flowShell) serverGo(url);
          else location.assign(url.pathname + url.search);
          return;
        }
        paint(true);
        syncUrl();
      }, 200);
    });
  }
  if (clearBtn && input) {
    clearBtn.addEventListener('click', function () {
      input.value = '';
      window.clearTimeout(timer);
      if (serverList) {
        var url = listUrl();
        if (current) url.searchParams.set('id', current);
        if (window.flowShell) serverGo(url);
        else location.assign(url.pathname + url.search);
        return;
      }
      paint(true);
      syncUrl();
      try { input.focus({ preventScroll: true }); } catch (e) { input.focus(); }
    });
  }
  root.querySelectorAll('[data-kt-chip]').forEach(function (chip) {
    chip.addEventListener('click', function (event) {
      if (serverList) return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      filter = chip.getAttribute('data-kt-chip') || 'alla';
      root.setAttribute('data-filter', filter);
      root.querySelectorAll('[data-kt-chip]').forEach(function (el) {
        var on = el === chip;
        el.classList.toggle('is-on', on);
        if (on) el.setAttribute('aria-selected', 'true');
        else el.removeAttribute('aria-selected');
      });
      paint(true);
      syncUrl();
    });
  });
  if (more) {
    more.addEventListener('click', function (event) {
      if (serverList) return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      shown += pageSize;
      paint(false);
    });
  }
  if (document.body.classList.contains('is-detail') && window.matchMedia('(max-width: 768px)').matches) {
    window.scrollTo(0, 0);
  }

  function bindKontaktCard() {
  document.querySelectorAll('[data-kt-threads]').forEach(function (slot) {
    if (slot.getAttribute('data-kt-threads-on') === '1') return;
    var url = slot.getAttribute('data-kt-threads') || '';
    if (!url) return;
    slot.setAttribute('data-kt-threads-on', '1');
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!data || !data.ok || !data.html) return;
        slot.outerHTML = data.html;
      })
      .catch(function () {});
  });
  document.querySelectorAll('[data-reveal]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var slot = btn.getAttribute('data-slot') || '';
      var saveForm = btn.closest('form');
      var field = saveForm ? saveForm.querySelector('input[name="owner_pnr_' + slot + '"]') : null;
      var status = document.querySelector('[data-pnr-status]');
      if (!field || !saveForm) return;
      if (btn.getAttribute('data-open') === '1') {
        field.value = field.getAttribute('data-mask') || '';
        btn.textContent = 'Visa';
        btn.setAttribute('data-open', '0');
        if (status) { status.hidden = true; status.textContent = ''; }
        return;
      }
      var body = new FormData();
      var idInput = saveForm.querySelector('input[name="id"]');
      var csrf = saveForm.querySelector('input[name="_csrf"]');
      body.append('action', 'kontakter.pnr');
      body.append('id', idInput ? idInput.value : '');
      body.append('slot', slot);
      if (csrf) body.append('_csrf', csrf.value);
      btn.disabled = true;
      if (status) { status.hidden = true; status.textContent = ''; }
      fetch(saveForm.getAttribute('action') || location.href, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        body: body,
        credentials: 'same-origin'
      }).then(function (res) { return res.json(); }).then(function (data) {
        btn.disabled = false;
        var pnr = data && data.row && data.row.personnummer ? String(data.row.personnummer) : '';
        if (!data || !data.ok || pnr === '') {
          if (status) { status.hidden = false; status.textContent = 'Kunde inte visa personnumret.'; }
          return;
        }
        field.setAttribute('data-mask', field.value);
        field.value = pnr;
        btn.textContent = 'Dölj';
        btn.setAttribute('data-open', '1');
      }).catch(function () {
        btn.disabled = false;
        if (status) { status.hidden = false; status.textContent = 'Kunde inte visa personnumret.'; }
      });
    });
  });

  var saveForm = root.querySelector('form.kt-form');
  var saveId = saveForm ? saveForm.querySelector('input[name="id"]') : null;
  if (saveForm && saveId && String(saveId.value || '').trim() !== '') {
    saveForm.setAttribute('data-kt-optimistic', '1');
    var smallNames = ['street', 'postal_code', 'city', 'fastighetsbeteckning', 'owner_name_1', 'owner_name_2', 'email', 'email2', 'email3', 'phone', 'phone2', 'ovrigt', 'vaxelriktare', 'laddbox'];
    // Personnummer sparas bara med Spara-knappen, aldrig via autosave.
    var heavyNames = ['owner_pnr_1', 'owner_pnr_2'];
    var saveBtn = saveForm.querySelector('.kt-save button[type="submit"]');
    function fieldValue(name) {
      var el = saveForm.elements[name];
      if (!el) return '';
      if (el.length && el[0] && el[0].type === 'radio') {
        var on = saveForm.querySelector('input[name="' + name + '"]:checked');
        return on ? String(on.value || '') : '';
      }
      return String(el.value || '');
    }
    function readSnap() {
      var snap = { contact_person: fieldValue('contact_person') };
      smallNames.concat(heavyNames).forEach(function (name) { snap[name] = fieldValue(name); });
      return snap;
    }
    function paintHeading(snap) {
      var h = document.querySelector('.kt-detail h2.crm-section-title');
      if (!h) return;
      var street = String(snap.street || '').trim();
      var city = String(snap.city || '').trim();
      var name = String(snap.owner_name_1 || '').trim();
      var text;
      if (copyCore) {
        text = name || 'Kontakt';
      } else {
        text = street && city ? street + ', ' + city : (street || name || 'Kontakt');
      }
      if (h.firstChild && h.firstChild.nodeType === 3) h.firstChild.nodeValue = text;
      else h.insertBefore(document.createTextNode(text), h.firstChild);
      var sub = document.querySelector('.kt-detail .kt-sub');
      if (sub) {
        if (copyCore) {
          var addr = street && city ? street + ', ' + city : street;
          sub.textContent = addr;
          sub.hidden = !addr;
        } else {
          sub.textContent = name;
          sub.hidden = !(street && name);
        }
      }
    }
    function setSaveBusy(on) {
      if (on) {
        if (saveForm.getAttribute('data-busy') === '1') return false;
        saveForm.setAttribute('data-busy', '1');
        if (saveBtn) {
          saveBtn.setAttribute('data-busy', '1');
          saveBtn.setAttribute('aria-busy', 'true');
          saveBtn.disabled = true;
        }
        return true;
      }
      saveForm.removeAttribute('data-busy');
      if (saveBtn) {
        saveBtn.removeAttribute('data-busy');
        saveBtn.removeAttribute('aria-busy');
        saveBtn.disabled = false;
      }
      return true;
    }
    var saved = readSnap();
    var saveTimer = 0;
    var saveGen = 0;
    // Pågående autosparning (utan personnummer). Spara väntar in den i stället för att skicka en andra POST.
    var flight = null;
    function heavyDirty() {
      return heavyNames.some(function (name) { return fieldValue(name) !== saved[name]; });
    }
    function savedText(data) {
      return (data && data.flash) ? String(data.flash) : 'Sparad.';
    }
    // Servern behåller en ägare vid autospar med tomt namn. Autospar får därför inte skicka det och markera det som sparat, annars skickar Spara aldrig borttagningen (#1174).
    function ownerCleared() {
      return fieldValue('owner_name_2').trim() === '' && String(saved.owner_name_2 || '').trim() !== '';
    }
    function push(includeHeavy) {
      if (!includeHeavy && heavyDirty()) return;
      if (!includeHeavy && ownerCleared()) return;
      var now = readSnap();
      var same = smallNames.concat(['contact_person']).concat(includeHeavy ? heavyNames : []).every(function (name) {
        return now[name] === saved[name];
      });
      if (same) return;
      if (includeHeavy && !setSaveBusy(true)) return;
      paintHeading(now);
      var gen = ++saveGen;
      var body = new FormData(saveForm);
      if (!includeHeavy) {
        body.delete('owner_pnr_1');
        body.delete('owner_pnr_2');
        body.append('kt_autosave', '1');
      }
      var sent = fetch(saveForm.getAttribute('action') || location.href, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
      }).then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (data) {
          if (!res.ok || !data || data.ok === false) {
            throw new Error((data && data.error) ? String(data.error) : 'Kunde inte spara.');
          }
          return data;
        });
      }).then(function (data) {
        if (includeHeavy) setSaveBusy(false);
        if (includeHeavy) ktSaveNote(savedText(data), false);
        if (gen === saveGen) saved = now;
      }).catch(function (err) {
        if (includeHeavy) setSaveBusy(false);
        // Användarens text behålls (ingen återställning). Så ser Spara ändringen som osparad och skickar om, och serverns fel visas igen.
        if (gen === saveGen) ktSaveNote(err && err.message ? err.message : 'Kunde inte spara.', true);
      });
      if (!includeHeavy) flight = sent;
    }
    function soon() {
      window.clearTimeout(saveTimer);
      saveTimer = window.setTimeout(function () { push(false); }, 400);
    }
    smallNames.forEach(function (name) {
      var el = saveForm.elements[name];
      if (!el) return;
      el.addEventListener('input', soon);
      el.addEventListener('change', function () { window.clearTimeout(saveTimer); push(false); });
    });
    saveForm.querySelectorAll('input[name="contact_person"]').forEach(function (radio) {
      radio.addEventListener('change', function () { window.clearTimeout(saveTimer); push(false); });
    });
    // Ett Spara-klick ska ge exakt ett anrop. Om autosparningen redan skickat samma ändringar körs push först när den är klar, och skickar då ingenting.
    saveForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (saveForm.getAttribute('data-busy') === '1') return;
      window.clearTimeout(saveTimer);
      if (flight) {
        flight.then(function () { push(true); });
        return;
      }
      push(true);
    });
<?= flow_fortnox_contact_guard_js($cur, $cid) ?><?= flow_spiris_contact_guard_js($cur, $cid) ?>  }
  var remBtn = document.querySelector('[data-kt-reminder]');
  var remDlg = document.getElementById('kt-reminder');
  if (remBtn && remDlg) {
    remBtn.addEventListener('click', function () {
      if (remDlg.showModal) remDlg.showModal();
      else remDlg.setAttribute('open', '');
    });
    var remForm = remDlg.querySelector('form');
    var remClose = function () {
      if (remDlg.close) remDlg.close();
      else remDlg.removeAttribute('open');
      if (remForm) remForm.reset();
    };
    if (window.flowDirtyGuard) {
      window.flowDirtyGuard.bind(remDlg, { form: remForm, close: remClose, closeButtons: '[data-kt-reminder-close]' });
    } else {
      remDlg.querySelectorAll('[data-kt-reminder-close]').forEach(function (btn) {
        btn.addEventListener('click', remClose);
      });
    }
  }
  // Read mode → Edit toggle
  document.querySelectorAll('[data-kt-edit]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var readCard = btn.closest('[data-kt-read]');
      var form = document.querySelector('[data-kt-form]');
      if (readCard) readCard.hidden = true;
      if (form) form.classList.remove('kt-form-hidden');
    });
  });
  // Flikar: Uppgifter | Tidslinje
  document.querySelectorAll('[data-kt-tab]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var name = btn.getAttribute('data-kt-tab');
      document.querySelectorAll('[data-kt-tab]').forEach(function (b) { b.classList.toggle('is-on', b === btn); });
      document.querySelectorAll('[data-kt-tab-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-kt-tab-pane') !== name; });
      if (name === 'tidslinje') ktTlLoad();
    });
  });
  var tlLoaded = false;
  function ktTlLoad(typ, fore) {
    var box = document.querySelector('[data-kt-tl]');
    if (!box) return;
    var base = box.getAttribute('data-kt-tl');
    if (!base) return;
    if (tlLoaded && !typ && !fore) return;
    var url = new URL(base, location.href);
    if (typ) url.searchParams.set('typ', typ);
    if (fore) url.searchParams.set('fore', fore);
    if (!fore) box.innerHTML = '<p class="muted">Laddar…</p>';
    fetch(url.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { box.innerHTML = '<p class="muted">Kunde inte ladda tidslinjen.</p>'; return; }
        if (fore) {
          var more = box.querySelector('[data-kt-tl-more]');
          if (more) more.remove();
          box.insertAdjacentHTML('beforeend', d.html.replace(/^<p class="kt-tl-senast[^<]*<\/p>/, '').replace(/^<nav[^]*?<\/nav>/, ''));
        } else {
          box.innerHTML = d.html;
        }
        tlLoaded = true;
        ktTlBind(box);
      }).catch(function () { if (!fore) box.innerHTML = '<p class="muted">Kunde inte ladda tidslinjen.</p>'; });
  }
  function ktTlBind(box) {
    box.querySelectorAll('[data-kt-tl-typ]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        tlLoaded = false;
        ktTlLoad(btn.getAttribute('data-kt-tl-typ') || undefined);
      });
    });
    var more = box.querySelector('[data-kt-tl-more]');
    if (more) more.addEventListener('click', function (e) {
      e.preventDefault();
      ktTlLoad(box.querySelector('[data-kt-tl-typ].is-on') ? box.querySelector('[data-kt-tl-typ].is-on').getAttribute('data-kt-tl-typ') || undefined : undefined, more.getAttribute('data-kt-tl-more'));
    });
  }
  // Auto-load timeline when it's the default tab (customers)
  if (copyCore && !tlLoaded) ktTlLoad();
  // Deferred «senast» loading when card was open.
  if (root && root.getAttribute('data-kt-last-defer') === '1') {
    root.removeAttribute('data-kt-last-defer');
    var ids = [];
    if (list) list.querySelectorAll('.item[data-id]').forEach(function (li) { ids.push(li.getAttribute('data-id')); });
    if (ids.length > 0) {
      var sUrl = new URL(root.getAttribute('data-list') || location.href, location.href);
      sUrl.searchParams.set('intent', 'senast');
      sUrl.searchParams.set('ids', ids.slice(0, 50).join(','));
      fetch(sUrl.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.ok || !d.last) return;
          if (list) list.querySelectorAll('.item[data-id]').forEach(function (li) {
            var id = li.getAttribute('data-id');
            var entry = d.last[id];
            if (!entry) return;
            var a = li.querySelector('.item-main');
            if (!a || a.querySelector('.kt-senast')) return;
            var days = Math.floor((Date.now() - new Date(entry.at.replace(' ', 'T') + 'Z').getTime()) / 86400000);
            var typs = { mejl: 'mejl', bokning: 'bokning', paminnelse: 'påminnelse', affar: 'affär', anteckning: 'anteckning' };
            var suf = typs[entry.typ] ? ' · ' + typs[entry.typ] : '';
            var txt = days <= 0 ? 'idag' + suf : days === 1 ? 'igår' + suf : 'för ' + days + ' dagar sedan' + suf;
            if (days > 365) txt = 'för över ett år sedan' + suf;
            var red = days >= 30;
            var p = document.createElement('p');
            p.className = 'kt-senast' + (red ? ' is-red' : '');
            p.textContent = 'Senast: ' + txt;
            var target = a.querySelector('.kt-row-' + 'text') || a; // delad sträng: raden finns bara för relationskunder
            target.appendChild(p);
          });
        }).catch(function () {});
    }
  }
  }
  bindKontaktCard();
  window.flowKontaktBindCard = bindKontaktCard;
})();
</script>
<?php endif;
$html = (string) ob_get_clean();
if ($ktFragment) {
    if (function_exists('flow_timing_span')) {
        flow_timing_span('kontakt', microtime(true) - ($GLOBALS['_FLOW_KONTAKT_T0'] ?? microtime(true)));
    }
    flow_json(['ok' => $cur !== null, 'html' => $html]);
}
return $html;
