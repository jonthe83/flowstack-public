<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/esign_links.php';

/**
 * Sälj & drift: Affärer (lista, filter, sidopanel, dialog Ny/Ändra affär). Vanliga formulär, ingen JS krävs för att läsa
 * eller byta steg. All data kommer från src/deals/domain.php (tenant-scopat); sidan kör ingen SQL. Renderas i flow_render_page,
 * så $flash och $error finns i scope.
 */

$flowDealPdo = flow_deal_pdo();
if (!$flowDealPdo instanceof PDO) {
    return '<section class="apple-app deals-page"><h1 class="crm-title">Sälj &amp; drift</h1><p class="muted">Affärer kräver databasen.</p></section>';
}
$dFilter = flow_deals_filter($_GET['f'] ?? null);
$dStaff = array_values(array_map('strval', flow_filter_staff(flow_selected_company())));
$dWho = trim((string) ($_GET['who'] ?? ''));
$dWho = in_array($dWho, $dStaff, true) ? $dWho : '';
$dQ = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$dOpenId = (int) ($_GET['open'] ?? 0);
$dView = (($_GET['vy'] ?? '') === 'tavla' && $dFilter !== 'lost') ? 'tavla' : 'lista';
$dRows = $dView === 'lista' ? flow_deal_list($flowDealPdo, $dFilter, $dWho, $dQ) : [];
// Tavlan: öppna och vunna hämtas var för sig (inte 'all' + filtrering), så att förlorade aldrig tränger ut öppna ur listans tak.
$dBoard = $dView === 'tavla' ? array_merge(flow_deal_list($flowDealPdo, 'open', $dWho, $dQ), flow_deal_list($flowDealPdo, 'won', $dWho, $dQ)) : [];
$dCounts = flow_deal_counts($flowDealPdo, $dWho);
$dOpen = $dOpenId > 0 ? flow_deal_detail($flowDealPdo, $dOpenId) : null;
$dEdit = $dOpen !== null && (string) ($_GET['andra'] ?? '') === '1';
$dBase = ['f' => $dFilter === 'open' ? null : $dFilter, 'who' => $dWho, 'q' => $dQ] + ($dView === 'tavla' ? ['vy' => 'tavla'] : []);
$dVyField = $dView === 'tavla' ? '<input type="hidden" name="vy" value="tavla">' : '';
$dMe = flow_deal_author();

$dStepBadge = static fn (array $d): string => '<span class="deals-st deals-st-' . e($d['status'] === 'lost' ? 'forlorad' : $d['step']) . '">' . e($d['step_label']) . '</span>';
$dDate = static function (string $at): string {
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
$dHidden = static fn (string $action, int $id = 0): string => flow_csrf_field()
    . '<input type="hidden" name="action" value="' . e($action) . '">'
    . ($id > 0 ? '<input type="hidden" name="id" value="' . $id . '">' : '')
    . '<input type="hidden" name="f" value="' . e($dFilter) . '">'
    . $dVyField;
$dAction = e(flow_url('index.php?p=affarer'));

$h = '<section class="apple-app deals-page">';
$h .= '<header class="deals-head"><div><h1 class="crm-title">' . e(flow_reminders_app_name()) . '</h1>'
    . '<p class="deals-sub">Affärerna samlade på ett ställe, med kontakt, belopp och steg.</p></div>'
    . '<div class="deals-head-tools"><form class="deals-search" method="get" action="' . $dAction . '"><input type="hidden" name="p" value="affarer">'
    . ($dFilter !== 'open' ? '<input type="hidden" name="f" value="' . e($dFilter) . '">' : '')
    . $dVyField
    . '<input type="search" name="q" value="' . e($dQ) . '" placeholder="Sök affär eller kontakt" aria-label="Sök affär eller kontakt"></form>'
    . '<a class="deals-btn" href="' . e(flow_deals_page_url($dBase + ['ny' => 1])) . '" data-deals-open="new">+ Ny affär</a></div></header>';
$h .= flow_flash_html($flash ?? null) . flow_error_html($error ?? null);
$h .= flow_salj_tabs_html('affarer', $dCounts['open']);

$h .= '<div class="deals-bar"><span class="deals-view" role="group" aria-label="Vy">'
    . '<a' . ($dView === 'lista' ? ' class="is-on" aria-current="true"' : '') . ' href="' . e(flow_deals_page_url(['vy' => 'lista', 'f' => $dFilter === 'open' ? null : $dFilter, 'who' => $dWho, 'q' => $dQ])) . '">Lista</a>'
    . '<a' . ($dView === 'tavla' ? ' class="is-on" aria-current="true"' : '') . ' href="' . e(flow_deals_page_url(['vy' => 'tavla', 'who' => $dWho, 'q' => $dQ])) . '">Tavla</a></span>';
foreach (['open' => 'Öppna', 'won' => 'Vunna', 'lost' => 'Förlorade', 'all' => 'Alla'] as $key => $label) {
    $on = $dView === 'lista' && $dFilter === $key;
    $url = $key === 'lost' ? ['f' => 'lost', 'who' => $dWho, 'q' => $dQ] : ['vy' => 'lista', 'f' => $key === 'open' ? null : $key, 'who' => $dWho, 'q' => $dQ];
    $h .= '<a class="deals-chip' . ($on ? ' is-on' : '') . '" href="' . e(flow_deals_page_url($url)) . '">' . e($label) . ' ' . $dCounts[$key] . '</a>';
}
$h .= '<span class="deals-bar-sp"></span><form method="get" action="' . $dAction . '"><input type="hidden" name="p" value="affarer">'
    . ($dFilter !== 'open' ? '<input type="hidden" name="f" value="' . e($dFilter) . '">' : '')
    . $dVyField
    . ($dQ !== '' ? '<input type="hidden" name="q" value="' . e($dQ) . '">' : '')
    . '<select class="deals-who" name="who" aria-label="Ansvarig" onchange="this.form.submit()"><option value="">Ansvarig: alla</option>';
foreach ($dStaff as $name) {
    $h .= '<option value="' . e($name) . '"' . ($name === $dWho ? ' selected' : '') . '>' . e($name) . '</option>';
}
$h .= '</select><noscript><button type="submit" class="deals-btn deals-btn-line">Visa</button></noscript></form></div>';

$h .= '<div class="deals-split' . ($dOpen !== null ? ' has-panel' : '') . '"><div class="deals-list">';
if ($dView === 'lista' && $dFilter === 'lost') {
    $h .= '<p class="deals-note">Förlorade affärer ligger utanför de fyra stegen och visas som lista.</p>';
}
if ($dView === 'tavla') {
    $cols = array_fill_keys(array_keys(FLOW_DEAL_STEPS), []);
    foreach ($dBoard as $d) {
        if (isset($cols[$d['step']])) {
            $cols[$d['step']][] = $d;
        }
    }
    $h .= '<div class="deals-board">';
    foreach (FLOW_DEAL_STEPS as $key => $label) {
        $sum = 0;
        foreach ($cols[$key] as $d) {
            $sum += (int) $d['amount_ore'];
        }
        $h .= '<section class="deals-col deals-col-' . e($key) . '"><div class="deals-col-h"><div class="deals-col-t"><b>' . e($label) . '</b><span>' . count($cols[$key]) . '</span></div>'
            . '<div class="deals-col-s">' . e(flow_deal_amount_text($sum)) . ' exkl. moms</div></div><div class="deals-cards">';
        foreach ($cols[$key] as $d) {
            $contact = trim(explode(' · ', (string) $d['contact'], 2)[0]);
            $h .= '<a class="deals-card' . ($dOpen !== null && $dOpen['id'] === $d['id'] ? ' is-on' : '') . '" href="' . e(flow_deals_page_url($dBase + ['open' => $d['id']])) . '">'
                . '<span class="n">' . e($d['name']) . '</span><span class="k">' . e($contact !== '' ? $contact : '–') . '</span>'
                . '<span class="r"><b>' . e($d['amount']) . '</b><span>' . e($d['assignee'] !== '' ? $d['assignee'] : '–') . '</span></span>'
                . ($d['stagnant'] ? '<span class="deals-warn">Står still</span>' : '') . '</a>';
        }
        $h .= '</div></section>';
    }
    $h .= '</div>';
    $won = count(array_filter($dBoard, static fn (array $d): bool => $d['step'] === 'vunnen'));
    $h .= '<div class="deals-foot"><span>Visar ' . count($dBoard) . ' affärer på tavlan: ' . (count($dBoard) - $won) . ' öppna och ' . $won . ($won === 1 ? ' vunnen' : ' vunna') . '</span>'
        . '<span>Förlorade affärer visas inte på tavlan. <a href="' . e(flow_deals_page_url(['f' => 'lost', 'who' => $dWho, 'q' => $dQ])) . '">Visa Förlorade ' . $dCounts['lost'] . '</a></span></div>';
    if ($dBoard === [] && $dCounts['all'] === 0 && $dQ === '' && $dWho === '') {
        $h .= '<p class="deals-empty">Inga affärer ännu. Skapa den första med + Ny affär.</p>';
    }
} elseif ($dRows === []) {
    $h .= '<p class="deals-empty">' . ($dQ !== '' || $dWho !== '' || $dFilter !== 'open' ? 'Inga affärer matchar.' : 'Inga affärer ännu. Skapa den första med + Ny affär.') . '</p>';
} else {
    $h .= '<table class="deals-tbl"><thead><tr><th>Affär</th><th>Kontakt</th><th class="deals-amt">Belopp</th><th>Steg</th>'
        . ($dOpen === null ? '<th class="deals-hide">Nästa steg</th><th class="deals-hide">Ansvarig</th><th class="deals-hide">Ändrad</th>' : '') . '</tr></thead><tbody>';
    foreach ($dRows as $d) {
        $note = trim(strtok((string) $d['note'], "\n") ?: '');
        $href = flow_deals_page_url($dBase + ['open' => $d['id']]);
        $h .= '<tr' . ($dOpen !== null && $dOpen['id'] === $d['id'] ? ' class="is-on"' : '') . '><td class="deals-name"><a href="' . e($href) . '">' . e($d['name']) . '</a>'
            . ($note !== '' ? '<small>' . e(mb_substr($note, 0, 80)) . '</small>' : '') . '</td>'
            . '<td>' . ($d['contact'] !== '' ? '<a class="deals-kont" href="' . e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $d['contact_id']]))) . '">' . e($d['contact']) . '</a>' : '–') . '</td>'
            . '<td class="deals-amt">' . e($d['amount']) . '</td><td>' . $dStepBadge($d) . '</td>'
            . ($dOpen === null ? '<td class="deals-hide">' . ($d['next_step_text'] !== '' ? e(mb_substr($d['next_step_text'], 0, 40)) . ($d['next_step_date'] !== '' ? ' <small>' . e($d['next_step_date']) . '</small>' : '') : ($d['stagnant'] ? '<span class="deals-warn">Står still</span>' : '–')) . '</td><td class="deals-mut deals-hide">' . e($d['assignee'] !== '' ? $d['assignee'] : '–') . '</td><td class="deals-mut deals-hide">' . e($dDate($d['updated_at'])) . '</td>' : '')
            . '</tr>';
    }
    $h .= '</tbody></table><div class="deals-foot"><span>Visar ' . count($dRows) . ' ' . ($dFilter === 'open' ? 'öppna ' : '') . 'affärer</span>'
        . ($dFilter === 'open' ? '<span>Öppna affärer tillsammans: ' . e(flow_deal_amount_text($dCounts['open_sum_ore'])) . '</span>' : '') . '</div>';
}
$h .= '</div>';

if ($dOpen !== null) {
    $steps = array_keys(FLOW_DEAL_STEPS);
    $curIdx = (int) array_search($dOpen['step'], $steps, true);
    $lost = $dOpen['status'] === 'lost';
    $h .= '<aside class="deals-panel" aria-label="Affär"><div class="deals-panel-h"><div class="deals-kicker">Affär</div><h2>' . e($dOpen['name']) . '</h2>' . $dStepBadge($dOpen)
        . '<div class="deals-amtbig">' . e($dOpen['amount']) . ($dOpen['amount_ore'] !== null ? '<small>exklusive moms</small>' : '') . '</div></div>';
    $h .= '<div class="deals-sec"><h3>Steg</h3><div class="deals-steps">';
    foreach (FLOW_DEAL_STEPS as $key => $label) {
        $i = (int) array_search($key, $steps, true);
        $cls = !$lost && $i === $curIdx ? ' is-on' : (!$lost && $i < $curIdx ? ' is-done' : '');
        $h .= '<form method="post" action="' . $dAction . '" class="' . trim($cls) . '">' . $dHidden('deal.step', $dOpen['id']) . '<input type="hidden" name="to" value="' . e($key) . '"><button type="submit">' . e($label) . '</button></form>';
    }
    $h .= '</div><div class="deals-lost"><form method="post" action="' . $dAction . '">' . $dHidden('deal.step', $dOpen['id'])
        . ($lost ? '<input type="hidden" name="to" value="oppna"><button type="submit">Öppna igen</button>' : 'Blev affären inte av? <input type="hidden" name="to" value="forlorad"><button type="submit">Markera som förlorad</button>')
        . '</form></div></div>';
    $h .= '<div class="deals-sec"><dl class="deals-kv"><dt>Kontakt</dt><dd>' . ($dOpen['contact'] !== '' ? '<a class="deals-kont" href="' . e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $dOpen['contact_id']]))) . '">' . e($dOpen['contact']) . '</a>' : '–') . '</dd>'
        . '<dt>Ansvarig</dt><dd>' . e($dOpen['assignee'] !== '' ? $dOpen['assignee'] : '–') . '</dd>'
        . '<dt>Förväntat avslut</dt><dd>' . e($dOpen['expected_close'] !== '' ? $dOpen['expected_close'] : '–') . '</dd>'
        . '<dt>Skapad</dt><dd>' . e(substr($dOpen['created_at'], 0, 10)) . '</dd></dl></div>';

    $dNextText = trim((string) ($dOpen['next_step_text'] ?? ''));
    $dNextDate = trim((string) ($dOpen['next_step_date'] ?? ''));
    $dStagnant = !empty($dOpen['stagnant']);
    $h .= '<div class="deals-sec"><h3>Nästa steg</h3>';
    if ($dNextText !== '') {
        $h .= '<p>' . e($dNextText) . ($dNextDate !== '' ? ' <span class="deals-m">' . e($dNextDate) . '</span>' : '') . '</p>';
    } else {
        $h .= '<p class="muted">Inget nästa steg satt.' . ($dStagnant ? ' <span class="deals-warn">Står still</span>' : '') . '</p>';
    }
    $h .= '<form class="deals-next-step" method="post" action="' . $dAction . '">' . $dHidden('deal.next_step', $dOpen['id'])
        . '<input type="text" name="next_step_text" maxlength="255" placeholder="Vad är nästa steg?" value="' . e($dNextText) . '" class="deals-in">'
        . '<input type="date" name="next_step_date" value="' . e($dNextDate) . '" class="deals-in">'
        . '<button type="submit" class="deals-btn deals-btn-line">Spara</button></form></div>';

    $h .= '<div class="deals-sec"><h3>Kopplat</h3>';
    if ($dOpen['links'] === []) {
        $h .= '<p class="muted">Inget kopplat ännu.</p>';
    }
    foreach ($dOpen['links'] as $l) {
        $h .= '<div class="deals-linkrow"><span>' . e($l['kind_label']) . ': ' . ($l['missing'] ? e($l['label']) : '<a href="' . e($l['href']) . '">' . e($l['label']) . '</a>') . '</span>'
            . '<span class="deals-m">' . e(trim($l['date'] . ' · ' . $l['status'], ' ·')) . '</span>'
            . '<form method="post" action="' . $dAction . '">' . $dHidden('deal.unlink', $dOpen['id']) . '<input type="hidden" name="link_id" value="' . (int) $l['link_id'] . '"><button type="submit" class="deals-linkbtn">Ta bort koppling</button></form></div>';
    }
    if ($dOpen['candidates'] !== []) {
        $h .= '<details><summary>Koppla…</summary><form method="post" action="' . $dAction . '">' . $dHidden('deal.link', $dOpen['id']) . '<select class="deals-in" name="link" required>';
        foreach ($dOpen['candidates'] as $c) {
            $h .= '<option value="' . e($c['kind'] . '|' . $c['ref_id']) . '">' . e($c['kind_label'] . ': ' . $c['label'] . ' ' . trim($c['date'] . ' ' . $c['status'])) . '</option>';
        }
        $h .= '</select><button type="submit" class="deals-btn deals-btn-line">Koppla</button></form></details>';
    }
    $h .= '</div>';

    // E-signering: knappen öppnar ett nytt utkast med kontakten ifylld. Härifrån går inget iväg till kunden.
    $dDocs = flow_esign_deal_docs((int) $dOpen['id']);
    $h .= '<div class="deals-sec"><h3>Avtal</h3>';
    foreach ($dDocs as $doc) {
        $h .= '<div class="deals-linkrow"><span>' . ($doc['href'] !== '' ? '<a href="' . e($doc['href']) . '">' . e($doc['title']) . '</a>' : e($doc['title'])) . '</span><span class="deals-m">' . e($doc['status'] . ($doc['wait'] !== '' ? ' · ' . $doc['wait'] : '')) . '</span></div>';
    }
    if (!$lost && $dOpen['step'] !== 'vunnen' && in_array('signerat', array_column($dDocs, 'lage'), true)) {
        $h .= '<form class="deals-next-step" method="post" action="' . $dAction . '">' . $dHidden('deal.step', $dOpen['id']) . '<input type="hidden" name="to" value="vunnen"><span>Avtalet är signerat.</span> <button type="submit" class="deals-btn deals-btn-line">Markera affären som vunnen</button></form>';
    }
    $h .= !flow_app_module_on('fullmakter') ? '' : ($dOpen['contact_id'] !== ''
        ? '<p><a class="deals-btn deals-btn-line" href="' . e(flow_url('index.php?' . http_build_query(['p' => 'fullmakter', 'affar' => (int) $dOpen['id']]))) . '">Skicka för signering</a></p><p class="muted">Skapar ett utkast med kontakten ifylld. Inget skickas förrän du själv skickar det.</p>'
        : '<p class="muted">Lägg till en kontakt för att skicka avtal.</p>');
    $h .= '</div>';

    $h .= '<div class="deals-sec"><h3>Anteckningar</h3><form class="deals-note-add" method="post" action="' . $dAction . '">' . $dHidden('deal.note', $dOpen['id'])
        . '<input type="text" name="body" maxlength="4000" placeholder="Skriv en anteckning…" aria-label="Ny anteckning" required><button type="submit" class="deals-btn deals-btn-line">Lägg till</button></form><ol class="deals-tl">';
    foreach ($dOpen['events'] as $ev) {
        $h .= '<li><div class="deals-m">' . e(substr((string) $ev['created_at'], 0, 10) . ' · ' . $ev['author_name']) . '</div><p>' . nl2br(e((string) $ev['body']), false) . '</p></li>';
    }
    if ($dOpen['note'] !== '') {
        $h .= '<li><div class="deals-m">Anteckning vid skapande</div><p>' . nl2br(e($dOpen['note']), false) . '</p></li>';
    }
    $h .= '</ol></div>';

    $h .= '<div class="deals-panel-f"><form method="post" action="' . $dAction . '" onsubmit="return confirm(\'Ta bort affären?\')">' . $dHidden('deal.delete', $dOpen['id']) . '<button type="submit" class="deals-del">Ta bort affären</button></form>'
        . '<a class="deals-btn" href="' . e(flow_deals_page_url($dBase + ['open' => $dOpen['id'], 'andra' => 1])) . '" data-deals-open="edit">Ändra</a></div></aside>';
}
$h .= '</div>';

// Dialogen Ny/Ändra affär. Samma formulär; öppnas av knappen (JS) eller av ?ny=1 / ?andra=1 (utan JS: visas som <dialog open>).
$dEditing = $dEdit ? $dOpen : null;
$dOpenAttr = ((string) ($_GET['ny'] ?? '') === '1' || $dEdit) ? ' open' : '';
$val = static fn (string $k, string $fallback = ''): string => e((string) ($dEditing[$k] ?? $fallback));
$h .= '<dialog class="deals-dlg" data-deals-dialog' . $dOpenAttr . '><form method="post" action="' . $dAction . '">'
    . $dHidden($dEditing !== null ? 'deal.update' : 'deal.create', $dEditing !== null ? (int) $dEditing['id'] : 0)
    . '<h2>' . ($dEditing !== null ? 'Ändra affär' : 'Ny affär') . '</h2><div class="deals-dlg-b">'
    . '<label class="deals-f"><span>Affärens namn</span><input class="deals-in" type="text" name="name" maxlength="191" required value="' . $val('name') . '"></label>'
    . '<div class="deals-f"><span>Kontakt</span><div><input class="deals-in" type="search" data-deals-contact-q autocomplete="off" placeholder="Sök kontakt" value="' . e((string) ($dEditing['contact'] ?? '')) . '" data-url="' . e(flow_url('index.php?p=affarer&intent=kontakt')) . '">'
    . '<input type="hidden" name="contact_id" value="' . $val('contact_id') . '"><ul class="deals-hits" data-deals-hits></ul>'
    . '<a href="' . e(flow_url('index.php?p=kontakter')) . '" target="_blank" rel="noopener">+ Skapa ny kontakt</a></div></div>'
    . '<div class="deals-f"><span>Belopp<small>exklusive moms, valfritt</small></span><div class="deals-two"><input class="deals-in" type="text" name="amount" inputmode="decimal" value="' . e($dEditing !== null && $dEditing['amount_ore'] !== null ? rtrim(rtrim(number_format($dEditing['amount_ore'] / 100, 2, ',', ''), '0'), ',') : '') . '"><span>kr</span></div></div>'
    . '<div class="deals-f"><span>Steg</span><div class="deals-pick">';
foreach (FLOW_DEAL_STEPS as $key => $label) {
    $h .= '<label><input type="radio" name="step" value="' . e($key) . '"' . ((string) ($dEditing['step'] ?? 'ny') === $key ? ' checked' : '') . '>' . e($label) . '</label>';
}
$h .= '</div></div><div class="deals-f"><span>Ansvarig</span><div class="deals-pick"><label><input type="radio" name="assignee" value=""' . (($dEditing['assignee'] ?? '') === '' && !in_array($dMe, $dStaff, true) ? ' checked' : '') . '>Ingen</label>';
foreach ($dStaff as $name) {
    $sel = $dEditing !== null ? $dEditing['assignee'] === $name : $name === $dMe;
    $h .= '<label><input type="radio" name="assignee" value="' . e($name) . '"' . ($sel ? ' checked' : '') . '>' . e($name) . '</label>';
}
$h .= '</div></div><label class="deals-f"><span>Förväntat avslut<small>valfritt</small></span><input class="deals-in" type="date" name="expected_close" value="' . $val('expected_close') . '"></label>'
    . '<label class="deals-f"><span>Anteckning</span><textarea class="deals-in" name="note" rows="3" maxlength="4000">' . e((string) ($dEditing['note'] ?? '')) . '</textarea></label>'
    . '<label class="deals-f"><span>Nästa steg<small>valfritt</small></span><input class="deals-in" type="text" name="next_step_text" maxlength="255" value="' . $val('next_step_text') . '"></label>'
    . '<label class="deals-f"><span>Datum för nästa steg<small>valfritt</small></span><input class="deals-in" type="date" name="next_step_date" value="' . $val('next_step_date') . '"></label></div>'
    . '<div class="deals-dlg-f"><a class="deals-btn deals-btn-line" href="' . e(flow_deals_page_url($dBase + ['open' => $dEditing['id'] ?? null])) . '" data-deals-close>Avbryt</a><button type="submit" class="deals-btn">Spara affär</button></div></form></dialog>';
$h .= '</section>';

return $h;
