<?php

declare(strict_types=1);

/**
 * Förhandsvisningens text, taggar, vyer, bolagslådor och sidomeny.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_quote_preview_text(string $tid): string
{
    if (flow_inkorg_side_sql()) {
        try {
            $d = flow_inkorg_side_peek('quote-preview');
        } catch (Throwable) {
            return '';
        }

        return flow_inkorg_quote_preview_doc_get($d, $tid);
    }
    $path = flow_inkorg_quote_preview_path();
    if (!is_file($path)) {
        return '';
    }
    $d = json_decode((string) file_get_contents($path), true);
    if (!is_array($d)) {
        return '';
    }

    return flow_inkorg_quote_preview_doc_get($d, $tid);
}

/** Produktetiketterna (Sol, Batteri, Elbilsladdare) enligt produktkopplingen i inställningarna. «ingen» i en vy = ingen av dem. */
function flow_inkorg_product_tag_ids(): array
{
    $key = flow_inkorg_dir() . '|' . flow_inkorg_settings_cache_stamp();
    if (($GLOBALS['_FLOW_INKORG_PTAGS'][0] ?? null) !== $key) {
        $GLOBALS['_FLOW_INKORG_PTAGS'] = [$key, array_values(array_unique(array_filter(array_map('strval', (array) (flow_inkorg_settings()['product_tags'] ?? [])))))];
    }
    return $GLOBALS['_FLOW_INKORG_PTAGS'][1];
}

// Etiketter och vyer ligger i rules.json (data), redigeras på p=inkorg-vyer.
function flow_inkorg_data_part(string $key): array
{
    flow_inkorg_rules();
    $d = flow_inkorg_json_file('rules.json');
    return is_array($d) ? (array) ($d[$key] ?? []) : [];
}

function flow_inkorg_tags(): array
{
    return flow_inkorg_data_part('tags');
}

function flow_inkorg_views(): array
{
    if (function_exists('flow_inkorg_views_read')) {
        return flow_inkorg_views_read();
    }
    if (function_exists('flow_cutover_views_list')) {
        $sql = flow_cutover_views_list();
        if (is_array($sql)) {
            return $sql;
        }
    }
    return array_values(flow_inkorg_data_part('views'));
}

function flow_inkorg_tag_save(string $id, string $name): array
{
    $id = strtolower(trim($id));
    if ($id === '') {
        $id = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtr(mb_strtolower($name), ['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'é' => 'e'])), '-');
    }
    if (!preg_match('/^[a-z0-9-]{1,40}$/', $id) || trim($name) === '') {
        throw new InvalidArgumentException('Ange ett namn på etiketten.');
    }
    return flow_inkorg_locked('rules.json', function (?array $d) use ($id, $name) {
        $d = $d ?? [];
        $d['tags'][$id] = ['name' => mb_substr(trim($name), 0, 40)];
        return [['id' => $id] + $d['tags'][$id], $d];
    });
}

function flow_inkorg_tag_delete(string $id): void
{
    flow_inkorg_locked('rules.json', function (?array $d) use ($id) {
        $d = $d ?? [];
        unset($d['tags'][$id]);
        $d['removed_tags'] = array_values(array_unique(array_merge((array) ($d['removed_tags'] ?? []), [$id])));
        return [null, $d];
    });
}

function flow_inkorg_view_save(array $in): array
{
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Ange ett namn på vyn.');
    }
    $status = array_values(array_intersect((array) ($in['status'] ?? []), array_keys(flow_inkorg_statuses())));
    $type = (string) ($in['type'] ?? '');
    $view = [
        'id' => trim((string) ($in['id'] ?? '')) !== '' ? (string) $in['id'] : 'v-' . bin2hex(random_bytes(4)),
        'name' => mb_substr($name, 0, 40),
        'owner' => preg_match('/^[\p{L}\p{N}]{0,40}$/u', (string) ($in['owner'] ?? '')) ? (string) ($in['owner'] ?? '') : '',
        'menu' => !empty($in['menu']),
        'company' => in_array((string) ($in['company'] ?? ''), flow_company_scan_ids(), true) ? (string) $in['company'] : '',
        'filter' => [
            'tag' => (string) ($in['tag'] ?? ''),
            'status' => $status,
            'type' => in_array($type, flow_inkorg_type_store_list(), true) ? $type : '',
            'priority' => in_array((string) ($in['priority'] ?? ''), ['1', '2', '3', '4'], true) ? (int) $in['priority'] : 0,
            'review' => !empty($in['review']),
            'deleted' => !empty($in['deleted']),
            'awaiting_quote' => !empty($in['awaiting_quote']),
            'types' => array_values(array_intersect((array) ($in['types'] ?? []), flow_inkorg_type_store_list())),
            'types_not' => array_values(array_intersect((array) ($in['types_not'] ?? []), flow_inkorg_type_store_list())),
            'tags_any' => array_values(array_intersect((array) ($in['tags_any'] ?? []), array_merge(['ingen'], array_map('strval', array_keys(flow_inkorg_tags()))))),
            'assignee' => preg_match('/^[A-Za-z0-9]{0,40}$/', (string) ($in['assignee'] ?? '')) ? (string) ($in['assignee'] ?? '') : '',
        ],
    ];
    if (flow_inkorg_views_store_in_sql()) {
        return flow_inkorg_views_sql_save($view);
    }
    return flow_inkorg_locked('rules.json', function (?array $d) use ($view) {
        $d = $d ?? [];
        $views = array_values((array) ($d['views'] ?? []));
        $found = false;
        foreach ($views as $i => $v) {
            if (($v['id'] ?? '') === $view['id']) {
                $views[$i] = $view;
                $found = true;
            }
        }
        if (!$found) {
            $views[] = $view;
        }
        $d['views'] = $views;
        return [$view, $d];
    });
}

function flow_inkorg_view_delete(string $id): void
{
    if ((!function_exists('flow_inkorg_views_json_rollback') || !flow_inkorg_views_json_rollback()) && function_exists('flow_cutover_sql') && flow_cutover_sql('inkorg_views') && function_exists('flow_inkorg_views_sql_delete')) {
        flow_inkorg_views_sql_delete($id);
        return;
    }
    flow_inkorg_locked('rules.json', function (?array $d) use ($id) {
        $d = $d ?? [];
        $d['views'] = array_values(array_filter((array) ($d['views'] ?? []), fn($v) => ($v['id'] ?? '') !== $id));
        $d['removed_views'] = array_values(array_unique(array_merge((array) ($d['removed_views'] ?? []), [$id])));
        return [null, $d];
    });
}

/**
 * Admin får ta bort vilken vy som helst. Ägaren får ta bort sin egen personliga vy. Delade vyer (utan ägare eller med annan ägare) kräver admin.
 *
 * @param array<string, mixed> $view tom om vyn inte finns
 */
function flow_inkorg_view_may_delete(array $view, bool $admin, string $me): bool
{
    if ($admin) {
        return true;
    }
    $owner = (string) ($view['owner'] ?? '');

    return $me !== '' && $owner !== '' && strcasecmp($owner, $me) === 0;
}

/**
 * CLA-35 punkt 20: icke-admin sparar bara sin egen vy och kan inte göra den delad. Ägaren tvingas till inloggad person.
 * Befintlig vy får bara skrivas över av admin eller ägaren (samma regel som borttagning).
 *
 * @param array<string, mixed> $p
 * @param array<string, mixed>|null $existing vyn med samma id, eller null för ny vy
 * @return array<string, mixed>
 */
function flow_inkorg_view_save_params(array $p, ?array $existing, bool $admin, string $me): array
{
    if ($existing !== null && !flow_inkorg_view_may_delete($existing, $admin, $me)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (!$admin) {
        if (!preg_match('/^[\p{L}\p{N}]{1,40}$/u', $me)) {
            throw new InvalidArgumentException('Inte behörig.');
        }
        $p['owner'] = $me;
    }

    return $p;
}

/** Vyer för ett bolag: vyer utan bolag gäller båda. */
function flow_inkorg_company_views(array $views, string $company): array
{
    return array_values(array_filter($views, fn($v) => in_array((string) ($v['company'] ?? ''), ['', $company], true)));
}

/** Alla/Allt är en översikt. Den öppnas via länk, aldrig som startvy. */
function flow_inkorg_view_is_alla(array $view): bool
{
    $id = (string) ($view['id'] ?? '');
    $name = mb_strtolower(trim((string) ($view['name'] ?? '')));

    return $id === 'v-allt' || in_array($name, ['allt', 'alla'], true);
}

/** Vy som får vara startvy. Historik, Alla och pensionerade vyer hoppas över. */
function flow_inkorg_view_can_start(array $view): bool
{
    if (function_exists('flow_inkorg_view_retired') && flow_inkorg_view_retired($view)) {
        return false;
    }
    if (function_exists('flow_inkorg_view_is_historik') && flow_inkorg_view_is_historik($view)) {
        return false;
    }
    if (flow_inkorg_view_is_alla($view)) {
        return false;
    }

    return (string) ($view['id'] ?? '') !== '';
}

/**
 * Standardvy: öppna ärenden som tillhör den inloggade.
 * Först personens sparade vy, sedan Öppna och Osorterat.
 * Historik och Alla väljs aldrig, oavsett ordning. De nås via länk.
 */
function flow_inkorg_default_view(array $views, ?string $me = null): string
{
    $me = $me ?? flow_inkorg_me_id();
    $views = flow_inkorg_company_views($views, flow_inkorg_box());
    if ($me !== '') {
        foreach ($views as $v) {
            if (!flow_inkorg_view_can_start($v)) {
                continue;
            }
            if (strcasecmp((string) ($v['owner'] ?? ''), $me) === 0) {
                return (string) $v['id'];
            }
        }
    }
    foreach (['v-oppna', 'v-osorterat'] as $want) {
        foreach ($views as $v) {
            if (!flow_inkorg_view_can_start($v)) {
                continue;
            }
            if (($v['id'] ?? '') === $want) {
                return $want;
            }
        }
    }
    foreach (['öppna', 'osorterat'] as $wantName) {
        foreach ($views as $v) {
            if (!flow_inkorg_view_can_start($v)) {
                continue;
            }
            if (mb_strtolower(trim((string) ($v['name'] ?? ''))) === $wantName) {
                return (string) $v['id'];
            }
        }
    }
    foreach ($views as $v) {
        if (flow_inkorg_view_can_start($v)) {
            return (string) $v['id'];
        }
    }

    return '';
}

/**
 * Vyn för den här laddningen. En mapp (även Historik) eller en sparad vy med sitt id vinner.
 * Tom, okänd eller pensionerad vy är Inkorg-mappen. En trasig länk som view=historik
 * ska inte falla till personens sparade vy och det gamla statusfiltret.
 */
function flow_inkorg_requested_view(string $requested, array $views, ?string $me = null): string
{
    $requested = trim($requested);
    if (function_exists('flow_inkorg_view_accept_id')) {
        $accepted = flow_inkorg_view_accept_id($requested);
        if ($accepted !== null) {
            $keepSaved = false;
            foreach (flow_inkorg_company_views($views, flow_inkorg_box()) as $v) {
                if (is_array($v) && (string) ($v['id'] ?? '') === $requested) {
                    $keepSaved = true;
                    break;
                }
            }
            if (!$keepSaved) {
                return $accepted;
            }
        }
    }
    if (function_exists('flow_inkorg_folder_by_id')) {
        if ($requested === '') {
            return 'v-inkorg';
        }
        if (flow_inkorg_folder_by_id($requested) !== null) {
            return $requested;
        }
    }
    $byId = [];
    foreach (flow_inkorg_company_views($views, flow_inkorg_box()) as $v) {
        if (!is_array($v)) {
            continue;
        }
        $id = (string) ($v['id'] ?? '');
        if ($id !== '') {
            $byId[$id] = $v;
        }
    }
    if ($requested !== '' && isset($byId[$requested]) && !(function_exists('flow_inkorg_view_retired') && flow_inkorg_view_retired($byId[$requested]))) {
        return $requested;
    }
    if ($requested === '' && !function_exists('flow_inkorg_folder_by_id')) {
        return flow_inkorg_default_view($views, $me);
    }

    return 'v-inkorg';
}

// ---------- tilldelning, svar och utkast (inget skickas) ----------

/** Skicka från Inkorgen: inställning «send_enabled» i inkorg/settings.json, standard PÅ (Sam 2026-10-14). Bara manuellt via Skicka. */
function flow_inkorg_send_enabled(): bool
{
    $d = flow_inkorg_json_file('settings.json');
    if (is_array($d) && array_key_exists('send_enabled', $d)) {
        return (bool) $d['send_enabled'];
    }

    // Saknas nyckeln är utskick på för kund 1 (Flow) och i den öppna demon (taket i src/demo_open.php). Andra kunder slår på det själva.
    return flow_tenant_param() === 1 || (function_exists('flow_demo_open_tenant_locked') && flow_demo_open_tenant_locked());
}

/**
 * Sant för varje inkorgsbolag (Huvudkontor och Filial): bolaget läses in via Graph och får automatik. Vad som får köras automatiskt avgör i stället
 * tidsgränsen (flow_inbox_auto_msg_ok) och de riktiga stoppen (no_auto, frozen, BRF, saknad mall eller ägare).
 */
function flow_inkorg_company_live(string $company): bool
{
    return true;
}

/** Manuella åtgärder (svara, skicka, stänga) av personal gäller alla kända inkorgsbolag. Automatik använder flow_inkorg_company_live. */
function flow_inkorg_company_manual(string $company): bool
{
    $company = $company === 'branch' ? 'branch' : $company;
    return $company !== '' && in_array($company, flow_company_scan_ids(), true);
}

/** Bolag från den här adressens ?box eller ?co. Tom sträng om adressen inte väljer. */
/** Kända Inkorg-bolag. Kundens inkorg_place known_boxes, annars bolagskatalogens egna nycklar. */
function flow_inkorg_known_boxes(): array
{
    $boxes = function_exists('flow_ext_inkorg_place') ? flow_ext_inkorg_place('known_boxes') : null;
    if (is_array($boxes) && $boxes !== []) {
        return array_values(array_map('strval', $boxes));
    }
    if (function_exists('flow_app_company_catalog')) {
        return array_map('strval', array_keys(flow_app_company_catalog()));
    }

    return [];
}

/** Bolag när inget är live eller personen saknar bolag: kundens hembox om den finns, annars första kända. */
function flow_inkorg_home_box(array $known): string
{
    $home = function_exists('flow_ext_inkorg_place') ? flow_ext_inkorg_place('home_box') : null;
    if (is_string($home) && in_array($home, $known, true)) {
        return $home;
    }

    return (string) ($known[0] ?? '');
}

function flow_inkorg_box_query(): string
{
    $known = flow_inkorg_known_boxes();
    foreach (['box', 'co'] as $k) {
        $get = function_exists('flow_normalize_company') ? (flow_normalize_company($_GET[$k] ?? null) ?? '') : (string) ($_GET[$k] ?? '');
        if (in_array($get, $known, true)) {
            return $get;
        }
    }

    return '';
}

/** Lås bolaget för resten av anropet och skriv sessionen medan den fortfarande är öppen. */
function flow_inkorg_box_pin(string $box): void
{
    if (!in_array($box, flow_inkorg_known_boxes(), true)) {
        return;
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed($box)) {
        return;
    }
    $prev = (string) ($GLOBALS['_FLOW_INKORG_BOX_PIN'] ?? '');
    if ($prev !== '' && $prev !== $box) {
        unset($GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP']);
    }
    $GLOBALS['_FLOW_INKORG_BOX_PIN'] = $box;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_inkorg_box'] = $box;
    }
}

/** Bolag i Inkorg: branch eller hq. Adressens ?box/?co vinner över sessionen när personen får det bolaget. Sessionen skrivs innan svaret. Ett bolag i Help Scout går att öppna som historik. */
function flow_inkorg_box(): string
{
    $known = flow_inkorg_known_boxes();
    $live = array_values(array_filter($known, 'flow_inkorg_company_live')) ?: [flow_inkorg_home_box($known)];
    $get = flow_inkorg_box_query();
    if ($get !== '' && flow_company_allowed($get)) {
        flow_inkorg_box_pin($get);

        return $get;
    }
    $pinned = (string) ($GLOBALS['_FLOW_INKORG_BOX_PIN'] ?? '');
    if (in_array($pinned, $known, true) && flow_company_allowed($pinned)) {
        return $pinned;
    }
    $s = (string) ($_SESSION['flow_inkorg_box'] ?? '');
    if (in_array($s, $known, true) && flow_company_allowed($s)) {
        return $s;
    }
    $actor = function_exists('flow_actor_companies') ? flow_actor_companies() : null;
    if (is_array($actor) && $actor === []) {
        // Inloggad utan person: hemboxen, inte det bolag som bara ligger som historik.
        return flow_inkorg_home_box($known);
    }
    if (is_array($actor) && $actor !== []) {
        // Hemma-kontoret ligger först i listan och är förvalet även när det ligger i Help Scout.
        $pick = (string) $actor[0];
        if (!in_array($pick, $known, true)) {
            foreach ($actor as $candidate) {
                if (in_array($candidate, $live, true)) {
                    $pick = (string) $candidate;
                    break;
                }
            }
        }
        if (in_array($pick, $known, true)) {
            flow_inkorg_box_pin($pick);

            return $pick;
        }
    }
    $me = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    $co = is_array($me) ? (string) ($me['company'] ?? '') : '';
    if (!in_array($co, $live, true)) {
        $co = function_exists('flow_selected_company') ? flow_selected_company() : flow_company_fallback();
    }
    return in_array($co, $live, true) ? $co : (string) $live[0];
}

/** Historik för ett bolag som inte hanteras i Inkorgen. Inget utskick och ingen automatik slås på. */
function flow_inkorg_box_readonly(): bool
{
    return !flow_inkorg_company_manual(flow_inkorg_box());
}

/** Vyer som visas i menyn (saknas flaggan = visas). Den öppna vyn visas alltid så man ser var man är. */
function flow_inkorg_menu_views(array $views, string $current = ''): array
{
    return array_values(array_filter($views, function ($v) use ($current) {
        if (!is_array($v) || (function_exists('flow_inkorg_view_retired') && flow_inkorg_view_retired($v))) {
            return false;
        }

        return ($v['menu'] ?? true) !== false || ($current !== '' && $v['id'] === $current);
    }));
}

/** Vänsterkolumnen i Inkorg (Mina/Alla + Inställningar), delas av Inkorg och Regler. */
/** @param array<string, string> $pre Förifyllning till Nytt ärende från kontaktkortets länk (nytt=<id>). */
function flow_inkorg_sidebar_html(string $vyId, string $page = 'inkorg', ?array $counts = null, array $pre = []): string
{
    $views = flow_inkorg_views();
    $box = flow_inkorg_box();
    $readonly = function_exists('flow_inkorg_box_readonly') && flow_inkorg_box_readonly();
    // Bara vyer med «Visa i menyn» för valt bolag (ändras på Vyer och etiketter). Övriga nås därifrån.
    $groups = ['' => flow_inkorg_menu_views(flow_inkorg_company_views($views, $box), $page === 'inkorg' ? $vyId : '')];
    if ($counts === null && function_exists('flow_inkorg_sidebar_saved_counts')) {
        $counts = flow_inkorg_sidebar_saved_counts($groups['']);
    }
    $staff = flow_inkorg_staff();
    $h = '<aside class="ix-views" aria-label="Vyer">';
    $fromCos = array_values(array_filter(flow_inkorg_compose_companies(), 'flow_inkorg_company_live'));
    $newCaseDialog = '';
    if (!$readonly && $fromCos !== []) {
        $h .= '<button type="button" class="ix-btn is-primary ix-new" onclick="document.getElementById(\'ix-newcase\').showModal()">+ Nytt ärende</button>';
        // Dialogen ligger utanför aside (syns även när sidopanelen är dold på mobil). Ett enda element för båda knapparna.
        $newCaseDialog = flow_inkorg_newcase_dialog_html($pre, $pre !== []);
    }
    foreach ($groups as $grp => $list) {
        if (!$list) {
            continue;
        }
        if ($grp !== '') {
            $h .= '<div class="ix-vh">' . e($grp) . '</div>';
        }
        foreach ($list as $v) {
            $label = flow_inkorg_count_label(is_array($counts) ? $counts : [], (string) $v['id']);
            $on = $page === 'inkorg' && $v['id'] === $vyId;
            $own = false ? ' <span class="ix-muted">· ' . e((string) ($staff[$v['owner']] ?? $v['owner'])) . '</span>' : '';
            $h .= '<a class="ix-v' . ($on ? ' is-on" aria-current="page' : '') . '" href="' . e(flow_url('index.php?p=inkorg&view=' . rawurlencode($v['id']) . '&box=' . rawurlencode($box))) . '"><span>' . e($v['name']) . $own . '</span><span class="n" data-ix-count="' . e((string) $v['id']) . '">' . e($label) . '</span></a>';
        }
    }
    $h .= '<div class="ix-vh">Inställningar</div>';
    foreach (['inkorg-regler' => 'Regler', 'inkorg-vyer' => 'Vyer och etiketter', 'inkorg-svar' => 'Färdiga svar'] as $pg => $label) {
        if ($pg === 'inkorg-regler' && (!function_exists('flow_is_admin') || !flow_is_admin())) {
            continue;
        }
        $nytt = $pg === 'inkorg-svar' ? ' <span class="ix-nytt">Nytt</span>' : '';
        $h .= '<a class="ix-v' . ($page === $pg ? ' is-on" aria-current="page' : '') . '" href="' . e(flow_url('index.php?p=' . $pg)) . '">' . e($label) . $nytt . '</a>';
    }
    return $h . '</aside>' . $newCaseDialog;
}
