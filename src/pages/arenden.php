<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sälj & drift: Ärenden (lista, filter, sidopanel, dialog Nytt ärende). Vanliga formulär, ingen JS krävs.
 * All data kommer från src/cases/domain.php (tenant-scopat); sidan kör ingen SQL.
 */

$cPdo = flow_case_pdo();
if (!$cPdo instanceof PDO) {
    return '<section class="apple-app deals-page"><h1 class="crm-title">Sälj &amp; drift</h1><p class="muted">Ärenden kräver databasen.</p></section>';
}
if ((string) ($_GET['vy'] ?? '') === 'makron') {
    $cUnsaved = ($error ?? null) !== null && ($_POST['action'] ?? '') === 'case.macro_save' ? flow_case_macro_from_post($_POST) : null;

    return flow_case_macros_page_html($cPdo, is_string($_GET['makro'] ?? null) ? $_GET['makro'] : '', flow_flash_html($flash ?? null) . flow_error_html($error ?? null), $cUnsaved);
}
$cFilter = flow_cases_filter($_GET['f'] ?? null);
$cStaff = array_values(array_map('strval', flow_filter_staff(flow_selected_company())));
$cWho = trim((string) ($_GET['who'] ?? ''));
$cWho = in_array($cWho, $cStaff, true) ? $cWho : '';
$cQ = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$cOpenId = (int) ($_GET['open'] ?? 0);
$cMe = flow_case_author();
$cRows = flow_case_list($cPdo, $cFilter, $cWho, $cQ);
$cCounts = flow_case_counts($cPdo, $cWho, $cMe);
$cOpen = $cOpenId > 0 ? flow_case_detail($cPdo, $cOpenId) : null;
$cBase = ['f' => $cFilter === 'my_open' ? null : $cFilter, 'who' => $cWho, 'q' => $cQ];

try {
    $dPdo = flow_deal_pdo();
    $dCounts = $dPdo instanceof PDO ? flow_deal_counts($dPdo, '') : ['open' => 0];
} catch (Throwable) {
    $dCounts = ['open' => 0];
}
$cAllOpen = $cCounts['my_open'] + $cCounts['unassigned'];

$cAction = e(flow_url('index.php?p=arenden'));
$cHidden = static fn (string $action, int $id = 0): string => flow_csrf_field()
    . '<input type="hidden" name="action" value="' . e($action) . '">'
    . ($id > 0 ? '<input type="hidden" name="id" value="' . $id . '">' : '')
    . '<input type="hidden" name="f" value="' . e($cFilter) . '">';

$cDate = static function (string $at): string {
    $day = substr($at, 0, 10);
    if ($day === date('Y-m-d')) {
        return 'Idag';
    }
    if ($day === date('Y-m-d', strtotime('-1 day'))) {
        return 'Igår';
    }
    $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $ts = $day === '' ? false : strtotime($day);

    return $ts === false ? '–' : date('j', $ts) . ' ' . $mon[(int) date('n', $ts) - 1];
};

$cStatusBadge = static fn (array $c): string => '<span class="cases-st cases-st-' . e($c['status']) . '">' . e($c['status_label']) . '</span>';
$cPrioBadge = static fn (array $c): string => $c['priority'] !== 'normal' ? ' <span class="cases-pri cases-pri-' . e($c['priority']) . '">' . e($c['priority_label']) . '</span>' : '';

$h = '<section class="apple-app deals-page cases-page">';
$h .= '<header class="deals-head"><div><h1 class="crm-title">' . e(flow_reminders_app_name()) . '</h1>'
    . '<p class="deals-sub">Ärenden samlade på ett ställe: status, ansvarig och tidslinje.</p></div>'
    . '<div class="deals-head-tools"><form class="deals-search" method="get" action="' . $cAction . '"><input type="hidden" name="p" value="arenden">'
    . ($cFilter !== 'my_open' ? '<input type="hidden" name="f" value="' . e($cFilter) . '">' : '')
    . '<input type="search" name="q" value="' . e($cQ) . '" placeholder="Sök ärende eller kontakt" aria-label="Sök ärende eller kontakt"></form>'
    . '<a class="deals-btn" href="' . e(flow_cases_page_url($cBase + ['ny' => 1])) . '" data-cases-open="new">+ Nytt ärende</a></div></header>';
$h .= flow_flash_html($flash ?? null) . flow_error_html($error ?? null);
$h .= flow_salj_tabs_html_v2('arenden', $cAllOpen, $dCounts['open']);

$h .= '<div class="deals-bar">';
foreach (['my_open' => 'Mina öppna', 'unassigned' => 'Otilldelade', 'waiting' => 'Väntar på kund', 'resolved' => 'Lösta', 'all' => 'Alla'] as $key => $label) {
    $on = $cFilter === $key;
    $h .= '<a class="deals-chip' . ($on ? ' is-on' : '') . '" href="' . e(flow_cases_page_url(['f' => $key === 'my_open' ? null : $key, 'who' => $cWho, 'q' => $cQ])) . '">' . e($label) . ' ' . $cCounts[$key] . '</a>';
}
$h .= '<span class="deals-bar-sp"></span><form method="get" action="' . $cAction . '"><input type="hidden" name="p" value="arenden">'
    . ($cFilter !== 'my_open' ? '<input type="hidden" name="f" value="' . e($cFilter) . '">' : '')
    . ($cQ !== '' ? '<input type="hidden" name="q" value="' . e($cQ) . '">' : '')
    . '<select class="deals-who" name="who" aria-label="Ansvarig" onchange="this.form.submit()"><option value="">Ansvarig: alla</option>';
foreach ($cStaff as $name) {
    $h .= '<option value="' . e($name) . '"' . ($name === $cWho ? ' selected' : '') . '>' . e($name) . '</option>';
}
$h .= '</select><noscript><button type="submit" class="deals-btn deals-btn-line">Visa</button></noscript></form></div>';

$h .= '<div class="deals-split' . ($cOpen !== null ? ' has-panel' : '') . '"><div class="deals-list">';
if ($cRows === []) {
    $h .= '<p class="deals-empty">' . ($cQ !== '' || $cWho !== '' || $cFilter !== 'my_open' ? 'Inga ärenden matchar.' : 'Inga ärenden ännu. Skapa det första med + Nytt ärende.') . '</p>';
} else {
    $h .= '<table class="deals-tbl"><thead><tr><th>#</th><th>Ämne</th><th class="cases-kont">Kontakt</th><th>Status</th><th>Prioritet</th>'
        . ($cOpen === null ? '<th class="deals-hide">Ansvarig</th><th class="deals-hide">Ändrad</th>' : '') . '</tr></thead><tbody>';
    foreach ($cRows as $c) {
        $href = flow_cases_page_url($cBase + ['open' => $c['id']]);
        $h .= '<tr' . ($cOpen !== null && $cOpen['id'] === $c['id'] ? ' class="is-on"' : '') . '>'
            . '<td class="cases-num">' . $c['case_number'] . '</td>'
            . '<td class="deals-name"><a href="' . e($href) . '">' . e($c['subject']) . '</a>' . flow_case_sla_badge_html($c['sla']) . '</td>'
            . '<td class="cases-kont">' . ($c['contact'] !== '' ? '<a class="deals-kont" href="' . e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $c['contact_id']]))) . '">' . e($c['contact']) . '</a>' : '–') . '</td>'
            . '<td>' . $cStatusBadge($c) . '</td>'
            . '<td>' . $cPrioBadge($c) . '</td>'
            . ($cOpen === null ? '<td class="deals-mut deals-hide">' . e($c['assignee'] !== '' ? $c['assignee'] : '–') . '</td><td class="deals-mut deals-hide">' . e($cDate($c['updated_at'])) . '</td>' : '')
            . '</tr>';
    }
    $h .= '</tbody></table><div class="deals-foot"><span>Visar ' . count($cRows) . ' ärenden</span></div>';
}
$h .= '</div>';

// Side panel: case detail
if ($cOpen !== null) {
    $h .= '<aside class="deals-panel" aria-label="Ärende"><div class="deals-panel-h"><div class="deals-kicker">Ärende #' . $cOpen['case_number'] . '</div><h2>' . e($cOpen['subject']) . '</h2>'
        . $cStatusBadge($cOpen) . $cPrioBadge($cOpen) . ' ' . flow_case_sla_badge_html($cOpen['sla']) . '</div>';

    // Status buttons
    $h .= '<div class="deals-sec"><h3>Status</h3><div class="deals-steps">';
    foreach (FLOW_CASE_STATUSES as $key => $label) {
        $cls = $cOpen['status'] === $key ? ' is-on' : '';
        $h .= '<form method="post" action="' . $cAction . '" class="' . trim($cls) . '">' . $cHidden('case.status', $cOpen['id']) . '<input type="hidden" name="to" value="' . e($key) . '"><button type="submit">' . e($label) . '</button></form>';
    }
    $h .= '</div></div>';

    // Priority
    $h .= '<div class="deals-sec"><h3>Prioritet</h3><div class="deals-steps">';
    foreach (FLOW_CASE_PRIORITIES as $key => $label) {
        $cls = $cOpen['priority'] === $key ? ' is-on' : '';
        $h .= '<form method="post" action="' . $cAction . '" class="' . trim($cls) . '">' . $cHidden('case.priority', $cOpen['id']) . '<input type="hidden" name="to" value="' . e($key) . '"><button type="submit">' . e($label) . '</button></form>';
    }
    $h .= '</div></div>';

    // Details
    $h .= '<div class="deals-sec"><dl class="deals-kv">'
        . '<dt>Kontakt</dt><dd>' . ($cOpen['contact'] !== '' ? '<a class="deals-kont" href="' . e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $cOpen['contact_id']]))) . '">' . e($cOpen['contact']) . '</a>' : '–') . '</dd>'
        . '<dt>Ansvarig</dt><dd>' . e($cOpen['assignee'] !== '' ? $cOpen['assignee'] : '–') . '</dd>'
        . '<dt>Källa</dt><dd>' . e($cOpen['source_label']) . '</dd>'
        . '<dt>Skapad</dt><dd>' . e(substr($cOpen['created_at'], 0, 10)) . '</dd>';
    if ($cOpen['inbox_thread_id'] !== '') {
        $h .= '<dt>Inkorg</dt><dd><a href="' . e(flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'id' => $cOpen['inbox_thread_id']]))) . '">Visa i Inkorg</a></dd>';
    }
    $h .= '</dl>';

    // Take button
    if ($cOpen['assignee'] === '' || $cOpen['assignee'] !== $cMe) {
        $h .= '<form method="post" action="' . $cAction . '">' . $cHidden('case.take', $cOpen['id']) . '<button type="submit" class="deals-btn deals-btn-line">Ta ärendet</button></form>';
    }
    $h .= '</div>';

    // Makron: ett klick ändrar ärendet och fyller i svarsrutan nedan
    $cSvarNames = array_column(flow_inkorg_svar_list(), 'name', 'id');
    $h .= '<div class="deals-sec"><h3>Makron</h3><div class="cases-macro-row">';
    foreach (flow_case_macros($cPdo) as $m) {
        $h .= '<form method="post" action="' . $cAction . '">' . $cHidden('case.macro', $cOpen['id']) . '<input type="hidden" name="macro_id" value="' . e($m['id']) . '">'
            . '<button type="submit" class="cases-macro" title="' . e(flow_case_macro_summary($m, $cSvarNames)) . '">' . e($m['name']) . '</button></form>';
    }
    $h .= '<a class="deals-kont" href="' . e(flow_cases_page_url(['vy' => 'makron'])) . '">Hantera</a></div></div>';
    $cReply = is_string($_GET['makro'] ?? null) ? flow_case_macro_reply($cPdo, $cOpen, $_GET['makro']) : '';

    // Thread: internal notes and public replies
    $h .= '<div class="deals-sec"><h3>Tråd</h3>';
    // Add note form with internal/public toggle
    $h .= '<div class="cases-note-add">';
    $h .= '<form method="post" action="' . $cAction . '">' . $cHidden('case.note', $cOpen['id'])
        . '<div class="cases-note-toggle"><label class="cases-toggle-int"><input type="radio" name="is_internal" value="1"' . ($cReply === '' ? ' checked' : '') . '> Intern anteckning</label>'
        . '<label class="cases-toggle-pub"><input type="radio" name="is_internal" value="0"' . ($cReply !== '' ? ' checked' : '') . '> Svar till kund</label></div>'
        . '<textarea name="body" rows="' . ($cReply === '' ? 3 : 9) . '" maxlength="8000" placeholder="Skriv en anteckning eller ett svar…" aria-label="Anteckning eller svar" required>' . e($cReply) . '</textarea>'
        . '<div class="cases-note-foot"><span class="cases-note-hint">Sparas i ärendet. Inget mejl skickas härifrån.</span><button type="submit" class="deals-btn deals-btn-line">Lägg till</button></div>'
        . '</form></div>';

    // Event timeline
    $h .= '<ol class="deals-tl">';
    foreach ($cOpen['events'] as $ev) {
        $internal = (int) ($ev['is_internal'] ?? 1);
        $kind = (string) ($ev['kind'] ?? '');
        $evCls = '';
        $evLabel = '';
        if ($kind === 'internal_note') {
            $evCls = ' cases-ev-internal';
            $evLabel = '<span class="cases-ev-tag">Internt</span>';
        } elseif ($kind === 'public_reply') {
            $evCls = ' cases-ev-public';
            $evLabel = '<span class="cases-ev-tag cases-ev-tag-pub">Svar till kund</span>';
        } elseif ($kind === 'customer_reply') {
            $evCls = ' cases-ev-customer';
            $evLabel = '<span class="cases-ev-tag cases-ev-tag-cust">Kund</span>';
        }
        $h .= '<li class="' . trim($evCls) . '">' . $evLabel . '<div class="deals-m">' . e(substr((string) $ev['created_at'], 0, 10) . ' · ' . ($ev['author_name'] !== '' ? $ev['author_name'] : 'System')) . '</div>'
            . '<p>' . nl2br(e((string) $ev['body']), false) . '</p></li>';
    }
    $h .= '</ol></div>';

    // Footer
    $h .= '<div class="deals-panel-f"><form method="post" action="' . $cAction . '" onsubmit="return confirm(\'Ta bort ärendet?\')">' . $cHidden('case.delete', $cOpen['id']) . '<button type="submit" class="deals-del">Ta bort</button></form></div></aside>';
}
$h .= '</div>';

// Dialog: New case
$cOpenAttr = (string) ($_GET['ny'] ?? '') === '1' ? ' open' : '';
$h .= '<dialog class="deals-dlg" data-cases-dialog' . $cOpenAttr . '><form method="post" action="' . $cAction . '">'
    . $cHidden('case.create')
    . '<h2>Nytt ärende</h2><div class="deals-dlg-b">'
    . '<label class="deals-f"><span>Ämne</span><input class="deals-in" type="text" name="subject" maxlength="255" required></label>'
    . '<div class="deals-f"><span>Kontakt <small>valfritt</small></span><div><input class="deals-in" type="search" data-deals-contact-q autocomplete="off" placeholder="Sök kontakt" data-url="' . e(flow_url('index.php?p=arenden&intent=kontakt')) . '">'
    . '<input type="hidden" name="contact_id" value=""><ul class="deals-hits" data-deals-hits></ul></div></div>'
    . '<div class="deals-f"><span>Prioritet</span><div class="deals-pick">';
foreach (FLOW_CASE_PRIORITIES as $key => $label) {
    $h .= '<label><input type="radio" name="priority" value="' . e($key) . '"' . ($key === 'normal' ? ' checked' : '') . '>' . e($label) . '</label>';
}
$h .= '</div></div><div class="deals-f"><span>Ansvarig</span><div class="deals-pick"><label><input type="radio" name="assignee" value="" checked>Ingen</label>';
foreach ($cStaff as $name) {
    $h .= '<label><input type="radio" name="assignee" value="' . e($name) . '"' . ($name === $cMe ? ' checked' : '') . '>' . e($name) . '</label>';
}
$h .= '</div></div>'
    . '<label class="deals-f"><span>Beskrivning <small>valfritt, intern anteckning</small></span><textarea class="deals-in" name="description" rows="3" maxlength="8000"></textarea></label></div>'
    . '<div class="deals-dlg-f"><a class="deals-btn deals-btn-line" href="' . e(flow_cases_page_url($cBase)) . '" data-cases-close>Avbryt</a><button type="submit" class="deals-btn">Skapa ärende</button></div></form></dialog>';
$h .= '</section>';

return $h;
