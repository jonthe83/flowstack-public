<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once __DIR__ . '/SettingsDomain.php';
require_once __DIR__ . '/SettingsIntegrations.php';
require_once __DIR__ . '/SettingsApiKeys.php';
require_once __DIR__ . '/SettingsOAuthClients.php';

function flow_app_module_off_page(?string $besked = null): never
{
    http_response_code(404);
    $besked ??= 'Den här delen är avstängd under Övrigt → Inställningar.';
    $body = '<div class="links-page"><h1>Modulen är avstängd</h1><p>' . e($besked) . '</p>'
        . '<p><a class="btn" href="' . e(flow_url('index.php?p=' . flow_app_home_slug())) . '">Till startsidan</a></p></div>';
    flow_layout('Avstängd · FLOW', 'links', $body);
    exit;
}

/**
 * Hjälptexten i avsnittet Bolag. Kund 1 faller tillbaka på katalogens första bolag när inget är på (samma regel som
 * flow_app_forced_company()); andra kunder gör inte det, så där står det inget om något bolag.
 *
 * @param array<string, string> $companies id => etikett
 */
function flow_app_company_settings_hint(array $companies): string
{
    $base = 'Slå på de bolag som ska gå att välja i menyn. När ett bolag är av syns inte dess knapp. ';
    if (flow_tenant_param() === 1) {
        return $base . 'När båda är av visas ingen bolagsväljare och appen använder ' . $companies[array_key_first($companies)] . '. Är bara ett på används det bolaget.';
    }

    return $base . 'När inget bolag är på visas ingen bolagsväljare. Är bara ett på används det bolaget.';
}

/** @param array<string, mixed>|null $edit Mallen som redigeras (id tomt = ny). */
function flow_app_settings_page_html(?string $flash = null, ?array $edit = null): string
{
    $s = flow_app_settings();
    $schema = flow_app_settings_schema();
    $admin = function_exists('flow_is_admin') && flow_is_admin();
    $row = static function (string $key) use ($s, $schema, $admin): string {
        $checked = !empty($s[$key]) ? ' checked' : '';
        $dis = $admin ? '' : ' disabled';
        return '<label class="app-set-row">'
            . '<input type="checkbox" role="switch" name="' . e($key) . '" value="1"' . $checked . $dis . '> '
            . '<span>' . e($schema[$key][0]) . '</span></label>';
    };
    $h = '<div class="links-page settings-page resp-page"><h1>Inställningar</h1>';
    if ($flash !== null && $flash !== '') {
        $h .= '<p class="flash" role="status">' . e($flash) . '</p>';
    }
    // Allmänt: formuläret (Bolag, Moduler, Stackar, Varumärke, Spara) och AI-medarbetare.
    $g = '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="app_settings.save">';
    $companies = flow_app_company_catalog();
    if ($companies !== []) {
        $g .= '<section class="u-card"><h2>Bolag</h2><p class="u-lead">' . e(flow_app_company_settings_hint($companies)) . '</p>';
        foreach (array_keys($companies) as $co) {
            $g .= $row('company_' . $co);
        }
        $g .= '</section>';
    }
    $g .= '<section class="u-card" id="moduler"><h2>Moduler</h2><p class="u-lead">' . e(flow_copy('En avstängd modul försvinner ur menyn och dess sidor visar att modulen är avstängd.', 'En modul som är av försvinner ur menyn och dess sidor visar att modulen är avstängd.')) . '</p>';
    $stacks = flow_app_stack_toggles_offered();
    foreach (['module_inkorg', 'module_reminders', 'module_bookings', 'module_notes', 'module_fullmakter'] as $k) {
        $g .= $row($k);
    }
    $g .= '</section>';
    if ($stacks) {
        $g .= '<section class="u-card"><h2>Stackar</h2><p class="u-lead">' . e(flow_copy('Instack och Calstack styrs av modulerna ovan. Här slår du av globalt sök och Användare (Teamstack). Inställningar nås via Övrigt → Admin.', 'Här slår du av sök och Användare. Du hittar Inställningar under Alla appar.')) . '</p>';
        $g .= $row('module_sok') . $row('module_team') . $row('module_whatsapp') . '</section>';
        $b = flow_brand_for_tenant(flow_tenant_param());
        $g .= '<section class="u-card"><h2>Varumärke</h2><p class="u-lead">Namnet visas i menyn, titeln och inloggningen. ' . e(flow_copy('Logotypen är en sökväg under assets/ (till exempel assets/img/logo.png). Lämna tomt för initialer.', 'Skriv sökvägen till din logotyp, till exempel assets/img/logo.png. Lämna tomt så visas dina initialer.')) . '</p>'
            . '<label class="u-field">Namn <input type="text" name="brand_name" maxlength="40" value="' . e($b['name']) . '"' . ($admin ? '' : ' disabled') . '></label>'
            . '<label class="u-field">Logotyp <input type="text" name="brand_logo" maxlength="300" value="' . e($b['logo']) . '"' . ($admin ? '' : ' disabled') . '></label></section>';
    }
    $g .= $admin ? '<p class="settings-actions"><button class="btn btn-primary" type="submit">Spara</button></p>' : '<p class="u-lead">Bara admin kan ändra.</p>';
    $g .= '</form>';
    // AI-medarbetare: länkkort bara för admin och bara när flaggan är på (annars laddas inget mer än flaggfilen).
    if ($admin && $edit === null) {
        require_once dirname(__DIR__) . '/ai/ai_flag.php';
        if (flow_ai_enabled()) {
            require_once dirname(__DIR__) . '/ai/AiView.php';
            $g .= flow_ai_settings_card_html();
        }
    }
    // Integrationer (KOM-84 PR 2): bara admin.
    $integ = $admin && $edit === null ? flow_integrations_card_html() : '';
    $integCount = substr_count($integ, 'data-integration="') + substr_count($integ, 'id="mejlkonton-google"');
    // API-nycklar (REST-API /api/v1): varje inloggad ser sina egna, admin hela kundens.
    $keys = $edit === null ? (flow_api_keys_card_html($admin) . flow_oauth_clients_card_html($admin)) : '';
    $mallar = $edit !== null && $admin ? flow_app_mall_edit_html($edit) : flow_app_mall_list_html($admin);
    $mallCount = $mallar !== '' ? flow_app_mall_count() : null;
    // Sätt lösenord för app.example.com: bara inloggad med kod på en värd med kampanjkod (src/password_login.php).
    $mfa = function_exists('flow_pwlogin_settings_html') ? flow_pwlogin_settings_html() : '';

    /** @var array<string, array{string, string, ?int}> $panels flik => [etikett, innehåll, räknare] */
    $panels = ['allmant' => ['Allmänt', $g, null]];
    if ($integ !== '') {
        $panels['integrationer'] = ['Integrationer', $integ, $integCount];
    }
    // Svarstider för Ärenden: bara admin hos kund med Sälj & drift.
    if ($admin && $edit === null && ($casePdo = flow_settings_cases_pdo()) !== null) {
        $panels['arenden'] = ['Ärenden', flow_case_sla_settings_html($casePdo), null];
    }
    if ($mallar !== '') {
        $panels['ordermallar'] = ['Ordermallar', $mallar, $mallCount];
    }
    if ($mfa !== '') {
        $panels['sakerhet'] = ['Säkerhet (MFA)', $mfa, null];
    }
    if ($keys !== '') {
        $panels['api-nycklar'] = ['API-nycklar', $keys, null];
    }
    $active = flow_settings_active_tab($edit, array_keys($panels));
    $h .= '<div class="settings-tabs" role="tablist" aria-label="Inställningar">';
    foreach ($panels as $id => [$label, , $count]) {
        $on = $id === $active;
        $h .= '<a class="settings-tab' . ($on ? ' is-on' : '') . '" role="tab" id="tab-' . e($id) . '" href="#' . e($id) . '" data-tab="' . e($id) . '" aria-controls="panel-' . e($id) . '" aria-selected="' . ($on ? 'true' : 'false') . '">'
            . e($label) . ($count !== null ? ' <span class="settings-tab-count">' . $count . '</span>' : '') . '</a>';
    }
    $h .= '</div>';
    foreach ($panels as $id => [, $body]) {
        $h .= '<div class="settings-panel' . ($id === $active ? '' : ' is-off') . '" role="tabpanel" id="panel-' . e($id) . '" data-panel="' . e($id) . '" aria-labelledby="tab-' . e($id) . '">' . $body . '</div>';
    }

    return $h . flow_settings_tabs_script() . '</div>';
}

/** Databasen när kunden har Ärenden, annars null. Laddar ärendekoden först här; kund 1 laddar den aldrig. */
function flow_settings_cases_pdo(): ?PDO
{
    if (flow_tenant_param() < 2) {
        return null;
    }
    require_once dirname(__DIR__) . '/cases.php';

    return flow_cases_enabled() ? flow_app_settings_pdo() : null;
}

/** Vilken flik som är öppen från början: ?tab=, mallredigering eller åtgärden som just postades. Annars Allmänt. */
function flow_settings_active_tab(?array $edit, array $tabs): string
{
    $want = 'allmant';
    $action = (string) ($_POST['action'] ?? '');
    if ($edit !== null) {
        $want = 'ordermallar';
    } elseif (isset($_GET['tab']) && is_string($_GET['tab'])) {
        $want = $_GET['tab'];
    } elseif (str_starts_with((string) ($_GET['flash'] ?? ''), 'Mallen är ')) {
        $want = 'ordermallar';
    } elseif (isset($_GET['flash']) && !str_starts_with($action, 'installningar.')) {
        $want = 'integrationer'; // kvittenser från Fortnox, Spiris och Microsoft 365 efter omdirigering
    } elseif (str_starts_with($action, 'installningar.integration_') || isset($_GET['m365_add'])) {
        $want = 'integrationer';
    } elseif (str_starts_with($action, 'installningar.mall_') || isset($_GET['mall'])) {
        $want = 'ordermallar';
    } elseif (str_starts_with($action, 'installningar.api_key_') || $action === 'installningar.oauth_revoke') {
        $want = 'api-nycklar';
    } elseif ($action === 'installningar.arende_sla') {
        $want = 'arenden';
    } elseif (str_starts_with($action, 'installningar.mfa_')) {
        $want = 'sakerhet';
    }

    return in_array($want, $tabs, true) ? $want : 'allmant';
}

/** Antal ordermallar (för räknaren på fliken). */
function flow_app_mall_count(): int
{
    return function_exists('flow_inkop_list') ? count(flow_inkop_list()) : 0;
}

/** Flikväxling och malfilter. Ren JS utan inline-stilar: flikarna växlar klassen is-off, hashen bevarar valet. */
function flow_settings_tabs_script(): string
{
    return '<script>(function(){var p=document.querySelector(".settings-page");if(!p){return}'
        . 'var tabs=p.querySelectorAll(".settings-tab"),panels=p.querySelectorAll(".settings-panel");'
        . 'function show(id){var ok=false;tabs.forEach(function(t){if(t.dataset.tab===id){ok=true}});if(!ok){return false}'
        . 'tabs.forEach(function(t){var on=t.dataset.tab===id;t.classList.toggle("is-on",on);t.setAttribute("aria-selected",on?"true":"false")});'
        . 'panels.forEach(function(x){x.classList.toggle("is-off",x.dataset.panel!==id)});return true}'
        . 'function fromHash(){var h;try{h=decodeURIComponent(location.hash.replace(/^#/,""))}catch(e){return ""}if(!h){return}'
        . 'if(show(h)){return}var el=document.getElementById(h);var pn=el&&el.closest(".settings-panel");'
        . 'if(pn&&show(pn.dataset.panel)){el.scrollIntoView()}}'
        . 'tabs.forEach(function(t){t.addEventListener("click",function(ev){ev.preventDefault();show(t.dataset.tab);'
        . 'if(history.replaceState){history.replaceState(null,"","#"+t.dataset.tab)}else{location.hash=t.dataset.tab}})});'
        . 'window.addEventListener("hashchange",fromHash);'
        . 'var q=new URLSearchParams(location.search).get("tab");if(!location.hash&&q){show(q)}fromHash();'
        . 'var bar=p.querySelector(".mall-bar");if(bar){var s=bar.querySelector(".mall-search"),kind="alla",'
        . 'chips=bar.querySelectorAll(".mall-chip"),rows=p.querySelectorAll(".mall-list tbody tr[data-kind]");'
        . 'function f(){var v=s.value.trim().toLowerCase();rows.forEach(function(r){r.hidden=!((kind==="alla"||r.dataset.kind===kind)&&(v===""||r.dataset.name.indexOf(v)>-1))})}'
        . 's.addEventListener("input",f);chips.forEach(function(c){c.addEventListener("click",function(){kind=c.dataset.kind;'
        . 'chips.forEach(function(x){x.classList.toggle("is-on",x===c)});f()})})}})();</script>';
}

function flow_app_mall_form_open(string $action, string $id): string
{
    return '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#ordermallar" class="mall-inline">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . e($id) . '">';
}

function flow_app_mall_list_html(bool $admin): string
{
    if (!function_exists('flow_inkop_list') && !flow_ext_require_module('inkop.php')) {
        return ''; // Ordermallarna (Inköp, kunder/flow, etapp 11f) laddas bara för Flow
    }
    $mallar = flow_inkop_list();
    $nSol = 0;
    foreach ($mallar as $m) {
        $nSol += $m['kind'] === 'sol' ? 1 : 0;
    }
    $h = '<section class="u-card" id="ordermallar"><h2>Ordermallar</h2><p class="u-lead">Mallarna som väljs i Ordrar. Högst ' . flow_inkop_mall_max() . ' mallar.</p>';
    if ($mallar === []) {
        $h .= '<p class="u-lead">Inga mallar än.</p>';
    }
    $chip = static fn (string $kind, string $label, int $n, bool $on): string => '<button type="button" class="mall-chip' . ($on ? ' is-on' : '') . '" data-kind="' . $kind . '">' . $label . ' (' . $n . ')</button>';
    $h .= '<div class="mall-bar"><input type="search" class="mall-search" placeholder="Sök mall…" aria-label="Sök mall" autocomplete="off">'
        . '<div class="mall-chips">' . $chip('alla', 'Alla', count($mallar), true) . $chip('sol', 'Solpaneler', $nSol, false) . $chip('batteri', 'Batteri', count($mallar) - $nSol, false) . '</div>'
        . ($admin ? '<a class="btn btn-primary mall-new" href="' . e(flow_url('index.php?p=installningar&mall=ny')) . '#ordermallar">+ Ny mall</a>' : '')
        . '</div>';
    $h .= '<div class="table-wrap"><table class="mall-list"><thead><tr><th>Namn</th><th>Typ</th><th>Rader</th><th>Senast ändrad</th><th class="mall-actions">Åtgärder</th></tr></thead><tbody>';
    foreach ($mallar as $m) {
        $id = (string) $m['id'];
        $sol = $m['kind'] === 'sol';
        $h .= '<tr data-kind="' . ($sol ? 'sol' : 'batteri') . '" data-name="' . e(mb_strtolower((string) $m['name'])) . '"><td><strong>' . e((string) $m['name']) . '</strong></td>'
            . '<td><span class="mall-type ' . ($sol ? 'is-sol' : 'is-batteri') . '">' . ($sol ? 'Solpaneler' : 'Batteri') . '</span></td>'
            . '<td>' . count($m['lines']) . '</td><td class="hint">' . e((string) $m['updated_at']) . '</td><td class="mall-actions">';
        if ($admin) {
            $h .= '<a class="btn btn-sm" href="' . e(flow_url('index.php?p=installningar&mall=' . rawurlencode($id))) . '#ordermallar">Redigera</a> '
                . flow_app_mall_form_open('installningar.mall_duplicate', $id) . '<button class="btn btn-sm" type="submit">Duplicera</button></form> '
                . flow_app_mall_form_open('installningar.mall_delete', $id)
                . '<button class="btn-trash" type="submit" title="Ta bort" aria-label="Ta bort" onclick="return confirm(' . e(json_encode('Ta bort mallen «' . $m['name'] . '»?', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) . ')">'
                . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14M10 11v6M14 11v6"/></svg></button></form>';
        }
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div>';

    return $h . ($admin ? '' : '<p class="u-lead">Bara admin kan ändra.</p>') . '</section>';
}

/** @param array<string, mixed> $m */
function flow_app_mall_edit_html(array $m): string
{
    $lines = is_array($m['lines'] ?? null) ? $m['lines'] : [];
    $lines[] = ['sku' => '', 'title' => '', 'qty' => ''];
    $row = static function (int $i, array $l): string {
        return '<tr><td><input name="lines[' . $i . '][sku]" value="' . e((string) ($l['sku'] ?? '')) . '" placeholder="Artikelnummer"></td>'
            . '<td><input name="lines[' . $i . '][title]" value="' . e((string) ($l['title'] ?? '')) . '" placeholder="Artikelnamn"></td>'
            . '<td><input name="lines[' . $i . '][qty]" type="number" min="0" class="mall-qty" value="' . e((string) ($l['qty'] ?? '')) . '"></td>'
            . '<td><button type="button" class="btn btn-danger-ghost" onclick="var r=this.closest(\'tr\');if(r.parentNode.children.length>1){r.remove()}else{r.querySelectorAll(\'input\').forEach(function(i){i.value=\'\'})}">Ta bort rad</button></td></tr>';
    };
    $kind = ($m['kind'] ?? 'batteri') === 'sol' ? 'sol' : 'batteri';
    $h = '<section class="u-card" id="ordermallar"><h2>' . (($m['id'] ?? '') === '' ? 'Ny mall' : 'Redigera mall') . '</h2>'
        . '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#ordermallar">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="installningar.mall_save"><input type="hidden" name="id" value="' . e((string) ($m['id'] ?? '')) . '">'
        . '<p><label>Namn <input name="name" maxlength="80" value="' . e((string) ($m['name'] ?? '')) . '"></label> '
        . 'Typ: <label><input type="radio" name="kind" value="batteri"' . ($kind === 'batteri' ? ' checked' : '') . '> Batteri</label> '
        . '<label><input type="radio" name="kind" value="sol"' . ($kind === 'sol' ? ' checked' : '') . '> Solpaneler</label></p>'
        . '<table id="mall-rader"><thead><tr><th>Artikelnummer</th><th>Artikelnamn</th><th>Antal</th><th></th></tr></thead><tbody>';
    foreach ($lines as $i => $l) {
        $h .= $row($i, is_array($l) ? $l : []);
    }
    $h .= '</tbody></table>'
        . '<p><button type="button" class="btn btn-sm" data-row="' . e($row(0, [])) . '" onclick="var b=document.querySelector(\'#mall-rader tbody\');b.insertAdjacentHTML(\'beforeend\',this.dataset.row.replace(/\\[0\\]/g,\'[\'+Date.now()+\']\'))"'
        . '>Lägg till rad</button></p>'
        . '<p class="settings-actions"><button class="btn btn-primary" type="submit">Spara</button> <a class="btn" href="' . e(flow_url('index.php?p=installningar&tab=ordermallar')) . '">Avbryt</a></p></form></section>';

    return $h;
}

/**
 * Mallåtgärder från inställningssidan. Avvisas utan CSRF eller admin. Ger meddelande.
 *
 * @param array<string, mixed> $post
 */
function flow_settings_mall_action(array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk || !$admin) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    if (!function_exists('flow_inkop_save') && !flow_ext_require_module('inkop.php')) {
        return 'Mallar saknas.';
    }
    $id = trim((string) ($post['id'] ?? ''));
    try {
        switch ((string) ($post['action'] ?? '')) {
            case 'installningar.mall_save':
                $post['lines'] = is_array($post['lines'] ?? null) ? array_values($post['lines']) : [];
                if ($id !== '' && !isset(flow_inkop_load()[$id])) {
                    return 'Mallen finns inte.';
                }
                flow_inkop_save($post);

                return 'Mallen är sparad.';
            case 'installningar.mall_duplicate':
                flow_inkop_duplicate($id);

                return 'Mallen är duplicerad.';
            case 'installningar.mall_delete':
                flow_inkop_delete($id);

                return 'Mallen är borttagen.';
        }
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    } catch (FlowInkopSqlMissingException $e) {
        return $e->getMessage();
    }

    return 'Okänd åtgärd.';
}

/**
 * Sparar posten eller avvisar den. Samma texter som sidan visade tidigare.
 *
 * @param array<string, mixed> $post
 */
function flow_settings_api_save_post(array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk || !$admin) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    $stacks = flow_app_stack_toggles_offered();
    $vals = [];
    foreach (array_keys(flow_app_settings_schema()) as $k) {
        $vals[$k] = !empty($post[$k]);
    }
    if ($stacks && array_key_exists('brand_name', $post)) {
        $brand = flow_app_brand_save((string) $post['brand_name'], (string) ($post['brand_logo'] ?? ''));
        if ($brand !== '') {
            return $brand;
        }
    }

    return flow_app_settings_save($vals) ? 'Sparat.' : 'Kunde inte spara.';
}

/**
 * Sparar kundens märke (tenant_settings.brand). Tomt namn och tom logotyp tar bort anpassningen (Flowstack igen).
 * Ogiltigt namn (för långt) eller ogiltig logotyp (inte en sökväg under assets/) avvisas, så att inget tyst blir initialer.
 *
 * @return string tom vid lyckad sparning, annars felet
 */
function flow_app_brand_save(string $name, string $logo): string
{
    $name = trim($name);
    $logo = trim($logo);
    $err = 'Varumärket kunde inte sparas. Namnet får vara högst 40 tecken och logotypen en sökväg under assets/.';
    $bad = preg_match('/[\x00-\x1F\x7F]/', $name . $logo) === 1 || mb_strlen($name) > 40
        || ($logo !== '' && (preg_match('#^assets/[A-Za-z0-9._/\-]+$#', $logo) !== 1 || str_contains($logo, '..')));
    $pdo = flow_app_settings_pdo(true);
    if ($bad || !$pdo instanceof PDO) {
        return $err;
    }
    $value = $name === '' && $logo === '' ? '' : (string) json_encode(['name' => $name, 'logo' => $logo], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    try {
        (new FlowTenantConfigRepository($pdo))->putSetting(flow_tenant_param(), 'brand', $value);
    } catch (Throwable) {
        return $err;
    }
    flow_tenant_config_reset();

    return '';
}

/** Sidan Övrigt → Inställningar. Anropas från index.php efter inloggning. */
function flow_app_settings_route(string $page): void
{
    if ($page !== 'installningar') {
        return;
    }
    $flash = null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'app_settings.save') {
        $flash = flow_settings_api_save_post(
            $_POST,
            flow_csrf_ok(),
            function_exists('flow_is_admin') && flow_is_admin()
        );
    }
    // MFA (src/mfa.php): för det inloggade e-postkontot.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array((string) ($_POST['action'] ?? ''), ['installningar.mfa_start', 'installningar.mfa_confirm'], true) && function_exists('flow_mfa_settings_action')) {
        $flash = flow_mfa_settings_action($_POST, flow_csrf_ok());
    }
    $admin = function_exists('flow_is_admin') && flow_is_admin();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'installningar.integration_probe') {
        flow_integ_probe_respond(flow_csrf_ok(), $admin);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'installningar.integration_sms_test') {
        flow_integ_sms_test_respond(flow_csrf_ok(), $admin);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && str_starts_with((string) ($_POST['action'] ?? ''), 'installningar.integration_')) {
        $flash = flow_settings_integration_action($_POST, flow_csrf_ok(), $admin);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && str_starts_with((string) ($_POST['action'] ?? ''), 'installningar.api_key_')) {
        $flash = flow_settings_api_key_action($_POST, flow_csrf_ok(), $admin);
        if (!empty($GLOBALS['_FLOW_API_NEW_KEY']) && !headers_sent()) {
            header('Cache-Control: no-store'); // sidan med klartextnyckeln får aldrig cachas
        }
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'installningar.oauth_revoke') {
        $flash = flow_settings_oauth_client_action($_POST, flow_csrf_ok(), $admin);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'installningar.arende_sla' && ($casePdo = flow_settings_cases_pdo()) !== null) {
        $flash = flow_case_sla_settings_action($casePdo, $_POST, flow_csrf_ok(), $admin);
    }
    $edit = null;
    // Bara de egna kvittenserna efter en omdirigering: en länk med ?flash= får inte visa godtycklig text.
    $done = ['Mallen är sparad.', 'Mallen är duplicerad.', 'Mallen är borttagen.'];
    $fortnoxFlash = defined('FLOW_FORTNOX_APP_FLASHES') && function_exists('flow_fortnox_app_configured') && flow_fortnox_app_configured() ? FLOW_FORTNOX_APP_FLASHES : [];
    $spirisFlash = defined('FLOW_SPIRIS_APP_FLASHES') && function_exists('flow_spiris_app_configured') && flow_spiris_app_configured() ? FLOW_SPIRIS_APP_FLASHES : [];
    if ($flash === null && isset($_GET['flash']) && flow_tenant_config_tenant() > 1) {
        require_once __DIR__ . '/SettingsM365.php'; // lat (se SettingsIntegrations): bara när en flash ska prövas, aldrig för kund 1
    }
    $m365Flash = defined('FLOW_M365_FLASHES') && function_exists('flow_m365_app_enabled') && flow_tenant_config_tenant() > 1 && flow_m365_app_enabled() ? FLOW_M365_FLASHES : [];
    if ($flash === null && isset($_GET['flash']) && in_array($_GET['flash'], array_merge($done, $fortnoxFlash, $spirisFlash, $m365Flash), true)) {
        $flash = $_GET['flash'];
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && str_starts_with((string) ($_POST['action'] ?? ''), 'installningar.mall_')) {
        $flash = flow_settings_mall_action($_POST, flow_csrf_ok(), $admin);
        if (in_array($flash, $done, true)) {
            flow_redirect(flow_url('index.php?p=installningar&flash=' . rawurlencode($flash)));
        }
        if ((string) $_POST['action'] === 'installningar.mall_save' && !str_ends_with($flash, 'sparad.')) {
            $edit = ['id' => (string) ($_POST['id'] ?? ''), 'name' => (string) ($_POST['name'] ?? ''), 'kind' => (string) ($_POST['kind'] ?? ''), 'lines' => is_array($_POST['lines'] ?? null) ? $_POST['lines'] : []];
        }
    } elseif (isset($_GET['mall']) && $admin) {
        $want = (string) $_GET['mall'];
        $edit = $want === 'ny' ? ['id' => '', 'name' => '', 'kind' => 'batteri', 'lines' => []] : ((function_exists('flow_inkop_load') || flow_ext_require_module('inkop.php')) ? (flow_inkop_load()[$want] ?? null) : null);
        if ($edit === null) {
            $flash = 'Mallen finns inte.';
        }
    }
    flow_layout('Inställningar · FLOW', 'links', flow_app_settings_page_html($flash, $edit));
    exit;
}
