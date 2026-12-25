<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
/** @var array $reminders */
/** @var array $visible */
/** @var array $counts */
/** @var array $tags */
/** @var string $view */
/** @var string|null $activeTag */
/** @var string $search */

$view = $view ?? 'today';
$counts = $counts ?? ['today' => 0, 'scheduled' => 0, 'all' => 0, 'waiting' => 0, 'done' => 0];
$tags = $tags ?? [];
$activeTag = $activeTag ?? null;
$search = $search ?? '';
$visible = $visible ?? ($reminders ?? []);
$visibleTotal = isset($visibleTotal) ? (int) $visibleTotal : count($visible);
$visibleNext = isset($visibleNext) ? (int) $visibleNext : null;
/** @var string|null $flash */
/** @var string|null $error */

$titles = [
    'today' => 'Idag',
    'scheduled' => 'Schemalagda',
    'all' => 'Alla',
    'waiting' => flow_copy('Väntande', 'Väntar'),
    'flagged' => flow_copy('Väntande', 'Väntar'),
    'done' => flow_copy('Slutförda', 'Klara'),
];
$viewTitle = $titles[$view] ?? 'Alla';
$dayNum = (new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('j');
$company = flow_selected_company();
$whoFilter = flow_reminder_who_filter();
// Inget namn valt (Alla valt, eller ingen person bakom inloggningen) = Alla är på.
$whoAllOn = $whoFilter === null;
$tagFilter = $tagFilter ?? flow_reminder_tag_filter();
$tagMode = $tagFilter['mode'] ?? 'none';
$activeTag = $tagMode === 'tag' ? ($tagFilter['tag'] ?? null) : null;
$tagQuery = flow_reminder_tag_query($tagFilter);
$companyRows = isset($remindersAll) && is_array($remindersAll) ? $remindersAll : [];
$whoCounts = (isset($whoCountsReady) && is_array($whoCountsReady) && $whoCountsReady !== [])
    ? $whoCountsReady
    : flow_reminder_who_counts($companyRows, $company, $view, $tagFilter, $search);
$whoDefault = $whoFilter ?? (function_exists('flow_reminder_mina_me_name') ? flow_reminder_mina_me_name($company) : flow_reminder_who_me_name($company));
$createAction = flow_reminders_url(['open' => null]);
// Sök visar träffar i alla vyer (#261) men flikarna hoppar inte till Alla; rensa = tillbaka dit man var.
$searching = $search !== '';
$homeView = flow_reminder_view();
$idagLeaveUrl = flow_reminders_url(['v' => $homeView, 'tag' => 'none', 'q' => '', 'open' => null]);
$tabTag = $searching ? 'none' : $tagQuery;
$tabUrl = static fn (string $v): string => flow_reminders_url(['v' => $v, 'tag' => $tabTag, 'q' => '', 'open' => null]);
$tabOn = static fn (string $v): string => (!$searching && $view === $v) ? ' is-on' : '';
// Idag-vyn delas i «Försenat» (datum passerat) och «Idag».
$grouped = $view === 'today' && !$searching && $visible !== [];
$lateCount = 0;
if ($grouped) {
    foreach ($visible as $row) {
        if (flow_reminder_is_late($row)) {
            $lateCount++;
        }
    }
}
$todayCount = $visibleTotal - $lateCount;
// Rubrikens underrad: «8 idag · 7 försenade» i Idag-vyn, annars antalet i vyn.
$subText = $grouped ? ((int) $counts['today'] . ' idag · ' . $lateCount . ' försenade') : ($visibleTotal . ' st');
$clockSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
$plusSvg = '<svg class="crm-add-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>';
$searchSvg = '<svg class="crm-search-ico" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.34-4.34"/></svg>';

ob_start();
echo flow_error_html($error ?? null);
$sectionTag = '';
if ($tagMode === 'tag' && $activeTag) {
    $sectionTag = '#' . $activeTag;
} elseif ($tagMode === 'none') {
    $sectionTag = 'utan tagg';
}
?>
<div class="apple-app crm-app">
<?php require_once dirname(__DIR__) . '/deals.php'; echo flow_deals_reminders_tabs_html(); ?>    <header class="crm-top">
        <div class="crm-top-text">
            <p class="apple-eyebrow"><?= e(flow_company_labels()[$company] ?? (flow_company_labels()[flow_company_first()] ?? '')) ?></p>
            <h1 class="crm-title"><?= e(flow_reminders_app_name()) ?></h1>
            <p class="crm-sub" data-js="crm-sub"><?= e($subText) ?></p>
            <a class="crm-trash-link" href="<?= e(flow_reminders_url(['v' => 'raderade', 'tag' => 'none', 'q' => '', 'open' => null])) ?>"><?= e(flow_copy('Raderade', 'Papperskorg')) ?></a>
        </div>
    <form class="apple-search" method="get" action="<?= e(flow_url('index.php')) ?>" data-js="apple-search">
        <input type="hidden" name="p" value="reminders">
        <input type="hidden" name="v" value="<?= e($homeView) ?>">
        <input type="hidden" name="co" value="<?= e($company) ?>">
        <?php if ($whoFilter): ?><input type="hidden" name="who" value="<?= e($whoFilter) ?>"><?php elseif ($whoAllOn): ?><input type="hidden" name="who" value="all"><?php endif; ?><input type="hidden" name="ws" value="<?= time() ?>">
        <input type="hidden" name="tag" value="all">
        <?= $searchSvg ?>
        <div class="apple-search-field">
            <input type="search" role="searchbox" lang="sv" name="q" value="<?= e($search) ?>" placeholder="<?= e(flow_copy('Sök namn, adress eller notering', 'Sök namn, adress eller anteckning')) ?>" autocomplete="off" spellcheck="false" data-js="apple-search-q" data-flow-quick-for="paminnelse"<?= flow_copy_attr() ?>>
            <a class="apple-search-clear" href="<?= e($idagLeaveUrl) ?>" data-js="search-clear" aria-label="Rensa sök"<?= $search === '' ? ' hidden' : '' ?>>×</a>
        </div>
    </form>
        <?php
        // Snabblistan: egna påminnelser i valt bolag (redan laddade i $reminders), senaste 30 dagarna.
        require_once __DIR__ . '/../search/flow_search_quick.php';
        $quickRows = [];
        foreach (($reminders ?? []) as $qr) {
            if (!is_array($qr) || (string) ($qr['updated_at'] ?? $qr['created_at'] ?? '') < date('Y-m-d H:i:s', time() - FLOW_SEARCH_QUICK_DAYS * 86400)) {
                continue; // Före namnuppslaget: gamla rader kostar inget
            }
            $quickRows[] = ['id' => (string) ($qr['id'] ?? ''), 't' => flow_reminder_heading($qr), 'r2' => '', 'phone' => flow_reminder_phone($qr), 'href' => flow_reminders_url(['open' => (string) ($qr['id'] ?? '')]), 'at' => (string) ($qr['updated_at'] ?? $qr['created_at'] ?? '')];
        }
        echo flow_search_quick_embed('paminnelse', flow_reminders_app_name(), $quickRows, time());
        ?>
        <button type="button" class="chip chip-primary crm-add" data-js="reminder-create" aria-haspopup="dialog" aria-controls="reminder-create"><?= $plusSvg ?><span><?= e(flow_copy('+ Lägg till', '+ Ny påminnelse')) ?></span></button>
    </header>
    <?= flow_flash_html($flash ?? null) ?>
    <?php if ($search !== ''): ?>
    <nav class="flow-scope-chips" aria-label="<?= e(flow_copy('Omfång för sökningen', 'Sök bland')) ?>" data-js="flow-scope" data-flow-scope-key="paminnelse">
        <?php foreach (['auto' => flow_copy('Auto', 'Automatiskt'), 'mina' => 'Mina', 'alla' => 'Alla', 'allt' => flow_copy('Även stängda', 'Med avslutade')] as $sKey => $sLabel): ?>
            <a class="chip<?= ($widenScope ?? 'auto') === $sKey ? ' is-on' : '' ?>" data-scope="<?= e($sKey) ?>" aria-current="<?= ($widenScope ?? 'auto') === $sKey ? 'true' : 'false' ?>" href="<?= e(flow_reminders_url(['scope' => $sKey, 'q' => $search])) ?>"><?= e($sLabel) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <span class="dock-home" data-dock-home="stats" hidden></span>
    <div class="smart-grid crm-stats" role="navigation" aria-label="<?= e(flow_copy('Vy', 'Visa')) ?>" data-js="reminder-tabs">
        <a class="smart-tile is-today<?= $tabOn('today') ?>" href="<?= e($tabUrl('today')) ?>">
            <b><?= (int) $counts['today'] ?></b>
            <span>Idag</span>
        </a>
        <a class="smart-tile is-done<?= $tabOn('done') ?>" href="<?= e($tabUrl('done')) ?>">
            <b><?= (int) $counts['done'] ?></b>
            <span>Klara</span>
        </a>
        <a class="smart-tile is-all<?= $tabOn('all') ?>" href="<?= e($tabUrl('all')) ?>">
            <b><?= (int) $counts['all'] ?></b>
            <span>Alla</span>
        </a>
        <a class="smart-tile is-waiting<?= $tabOn('waiting') ?>" href="<?= e($tabUrl('waiting')) ?>">
            <b><?= (int) ($counts['waiting'] ?? 0) ?></b>
            <span>Väntar</span>
        </a>
    </div>


    <span class="dock-home" data-dock-home="tags" hidden></span>
    <div class="tag-block crm-tags apple-side">
        <div class="tag-chips tag-chips-mode crm-scroll">
            <a class="tag-chip<?= $tagMode === 'all' ? ' is-on' : '' ?>" href="<?= e(flow_reminders_url(['tag' => 'all', 'open' => null])) ?>">Alla taggar</a>
            <a class="tag-chip<?= $tagMode === 'none' ? ' is-on' : '' ?>" href="<?= e(flow_reminders_url(['tag' => 'none', 'open' => null])) ?>">Utan tagg</a>
            <?php foreach (flow_reminder_tag_choices() as $tag): ?>
                <?php $tagOn = $tagMode === 'tag' && $activeTag && strcasecmp($activeTag, $tag) === 0; ?>
                <a class="tag-chip<?= $tagOn ? ' is-on' : '' ?>" href="<?= e(flow_reminders_url(['tag' => $tagOn ? 'none' : $tag, 'open' => null])) ?>">#<?= e($tag) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="tag-chips tag-chips-list crm-scroll" hidden>
            <?php foreach (flow_reminder_tag_choices() as $tag): ?>
                <a class="tag-chip" href="<?= e(flow_reminders_url(['tag' => $tag, 'open' => null])) ?>">#<?= e($tag) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <span class="dock-home" data-dock-home="who" hidden></span>
    <div class="cal-filter crm-who">
        <div class="cal-filter-main crm-scroll">
            <?php
            $meName = function_exists('flow_reminders_sql_mina_name')
                ? flow_reminders_sql_mina_name($company)
                : (function_exists('flow_who_me_name') ? flow_who_me_name() : '');
            $meName = $meName !== '' ? $meName : null;
            $minaOn = $meName !== null && $whoFilter !== null && strcasecmp($whoFilter, $meName) === 0;
            ?>
            <?php // Okänd person: listan visar Alla med en rad om det, men Mina-chipet räknar 0 (inte Alla-talet). ?>
            <a class="chip<?= $minaOn ? ' is-on' : '' ?>" data-scope="mina" href="<?= e(flow_reminders_url(['who' => $meName ?? 'all', 'open' => null])) ?>">Mina<span class="chip-count"><?= (int) ($meName !== null ? ($whoCounts[$meName] ?? 0) : 0) ?></span></a>
            <a class="chip<?= $whoAllOn ? ' is-on' : '' ?>" data-scope="alla" href="<?= e(flow_reminders_url(['who' => 'all', 'open' => null])) ?>">Alla<span class="chip-count"><?= (int) ($whoCounts['all'] ?? 0) ?></span></a>
            <?php if ($meName === null): ?>
                <p class="who-scope-note" role="status" data-mina-fallback="1"><?= e(flow_copy('Din e-postadress finns inte i personregistret, visar alla', 'Vi hittar inte din e-postadress bland användarna, så alla visas.')) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <section class="apple-main crm-main">
        <?php if (!$grouped): ?>
        <header class="apple-head crm-section-head">
            <h2 class="crm-section-title"><?= e($searching ? 'Sökträffar' : $viewTitle) ?><?php if ($sectionTag !== '' && !$searching): ?><span class="crm-section-tag"> · <?= e($sectionTag) ?></span><?php endif; ?></h2>
            <strong><?= $visibleTotal ?></strong>
        </header>
        <?php endif; ?>
        <a class="visually-hidden" data-js="close-row" href="<?= e(flow_reminders_url(['open' => null])) ?>">Avbryt</a>

        <?php if (!empty($searchFallback)): ?>
            <p class="crm-search-fallback" data-js="search-fallback">Hittade inte exakt det du letade efter – kanske hjälper någon av dessa?</p>
        <?php endif; ?>
<?php // Helt tom påminnelselista i bolaget (inga filter, Alla på): kundens förklaring med knapp. ?>
<?php $pamFirst = $visible === [] && !$searching && $whoAllOn && $activeTag === null && (int) $counts['all'] + (int) $counts['done'] + (int) ($counts['waiting'] ?? 0) === 0 && flow_copy_core(); ?>
        <?php if (!$visible): ?>
            <?php if ($pamFirst): ?><div class="pam-first"><div class="empty empty-first"><p><strong>Du har inga påminnelser än.</strong></p><p>Skapa din första, så ser du den här.</p><button type="button" class="chip chip-primary crm-add" onclick="document.querySelector('[data-js=reminder-create]').click()">+ Ny påminnelse</button></div></div><?php else: ?><?= flow_empty_html() ?><?php endif; ?>
            <?php if ($search !== ''): ?><div class="flow-step3-box" data-flow-step3="paminnelse" data-q="<?= e($search) ?>"></div><?php endif; ?>
        <?php endif; ?>

        <?php $deskOpen = function_exists('flow_reminder_open_id') ? flow_reminder_open_id() : 0; ?>
        <?php if (function_exists('flow_reminder_arrived_preload')) { flow_reminder_arrived_preload($visible); } ?>
        <div class="pam-board is-side-collapsed" data-js="pam-board" data-open="<?= $deskOpen > 0 ? '1' : '0' ?>">
        <div class="pam-board-list">
        <ul class="list apple-list" data-total="<?= $visibleTotal ?>" data-list-stamp="<?= e(flow_reminder_list_stamp($visible)) ?>"<?= $grouped ? ' data-groups="today"' : '' ?>>
            <?php if ($grouped): ?>
                <li class="crm-group is-late" data-group="late"<?= $lateCount > 0 ? '' : ' hidden' ?>>
                    <h2 class="crm-section-title">Försenat<?php if ($sectionTag !== ''): ?><span class="crm-section-tag"> · <?= e($sectionTag) ?></span><?php endif; ?></h2>
                    <strong><?= $lateCount ?></strong>
                </li>
            <?php endif; ?>
            <?php $todayHeadDone = !$grouped; ?>
            <?php $lastWidenLabel = null; ?>
            <?php foreach ($visible as $row): ?>
                <?php $rowWiden = $widenLabel[(int) ($row['id'] ?? 0)] ?? null; ?>
                <?php if ($rowWiden !== $lastWidenLabel): $lastWidenLabel = $rowWiden; ?>
                    <?php if ($rowWiden !== null): ?><li class="crm-search-fallback crm-widen-tag" data-widen="<?= e($rowWiden) ?>"><?= e($rowWiden) ?></li><?php endif; ?>
                <?php endif; ?>
                <?php if (!$todayHeadDone && !flow_reminder_is_late($row)): $todayHeadDone = true; ?>
                    <li class="crm-group" data-group="today">
                        <h2 class="crm-section-title">Idag<?php if ($sectionTag !== ''): ?><span class="crm-section-tag"> · <?= e($sectionTag) ?></span><?php endif; ?></h2>
                        <strong><?= $todayCount ?></strong>
                    </li>
                <?php endif; ?>
                <?php if ($deskOpen > 0 && (int) ($row['id'] ?? 0) === $deskOpen && function_exists('flow_pam_desk_pin')): ?>
                    <?= flow_pam_desk_pin($row) ?>
                <?php endif; ?>
                <?= flow_reminder_row($row) ?>
            <?php endforeach; ?>
            <?php if (!$todayHeadDone): ?>
                <li class="crm-group" data-group="today" hidden>
                    <h2 class="crm-section-title">Idag<?php if ($sectionTag !== ''): ?><span class="crm-section-tag"> · <?= e($sectionTag) ?></span><?php endif; ?></h2>
                    <strong>0</strong>
                </li>
            <?php endif; ?>
        </ul>

        <?php if ($visibleNext !== null): ?>
            <a class="crm-more" href="<?= e(flow_reminders_url(['offset' => $visibleNext, 'open' => null])) ?>" data-js="reminder-more" data-offset="<?= $visibleNext ?>">Visa fler</a>
        <?php endif; ?>
        </div>
        <div class="pam-mid" data-js="pam-mid">
            <?php if (!$pamFirst): ?><p class="pam-mid-empty">Välj en påminnelse</p>
<?php endif; ?>
            <div class="pam-mid-list apple-list" data-js="pam-mid-list"></div>
        </div>
        <button type="button" class="pam-kcard-tab" data-js="pam-side-toggle" aria-expanded="false" aria-controls="pam-kcard" aria-label="<?= e(flow_copy('Visa sidopanelen', 'Visa kontaktkortet')) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><span><?= e(flow_copy('Kundkort', 'Kontaktkort')) ?></span></button>
        <aside class="pam-side" id="pam-kcard" data-js="pam-side" aria-label="<?= e(flow_copy('Kund', 'Kontakt')) ?>">
            <button type="button" class="pam-side-toggle" data-js="pam-side-close" aria-label="<?= e(flow_copy('Stäng kundkortet', 'Stäng kontaktkortet')) ?>"><span class="pam-side-arrow" aria-hidden="true">›</span></button>
            <h2 class="pam-side-kicker"><?= e(flow_copy('Kundkort', 'Kontaktkort')) ?></h2>
            <div class="pam-side-body" data-js="pam-side-body"></div>
        </aside>
        </div>
        <button type="button" class="close-pad" data-js="close-pad" aria-label="Stäng" hidden></button>
    </section>
</div>
<script>
(function () {
  /* Skrivbord (från 920 px): vyer, Mina/Alla och taggar flyttas in i sidopanelens .side-slot. Samma element och data-js, bara en annan plats. Mobil: de ligger kvar i sidan. */
  var parts = [['stats', '.crm-stats'], ['who', '.crm-who'], ['tags', '.crm-tags']];
  var mq = window.matchMedia ? window.matchMedia('(min-width: 920px)') : null;
  function dock() {
    var slot = document.querySelector('.chrome .side-slot');
    if (!slot) { return; }
    var on = !!(mq && mq.matches);
    parts.forEach(function (p) {
      var el = document.querySelector(p[1]);
      var home = document.querySelector('[data-dock-home="' + p[0] + '"]');
      if (!el || !home) { return; }
      if (on && el.parentNode !== slot) { slot.appendChild(el); }
      else if (!on && el.parentNode === slot) { home.parentNode.insertBefore(el, home.nextSibling); }
    });
  }
  var pending = false;
  /* Skriv bara när texten ändrats, annars väcker skrivningen observatören igen och igen. */
  function put(el, text) { if (el.textContent !== text) { el.textContent = text; } }
  function sub() {
    pending = false;
    var el = document.querySelector('[data-js="crm-sub"]');
    if (!el) { return; }
    var list = document.querySelector('.crm-app .apple-list > .crm-group[data-group]');
    var today = document.querySelector('.smart-tile.is-today b');
    if (list && today) {
      var ids = {};
      document.querySelectorAll('.crm-app .item.is-late[data-id]').forEach(function (r) { ids[r.getAttribute('data-id')] = 1; });
      put(el, (parseInt(today.textContent, 10) || 0) + ' idag · ' + Object.keys(ids).length + ' försenade');
      return;
    }
    var n = document.querySelector('.apple-head strong');
    if (n) { put(el, (n.textContent || '0').trim() + ' st'); }
  }
  function queue() {
    if (pending) { return; }
    pending = true;
    (window.requestAnimationFrame || setTimeout)(sub);
  }
  window.__pamDock = dock;
  dock();
  if (mq && !window.__pamDockMq) {
    window.__pamDockMq = true;
    var onMq = function () { if (window.__pamDock) { window.__pamDock(); } };
    if (mq.addEventListener) { mq.addEventListener('change', onMq); } else if (mq.addListener) { mq.addListener(onMq); }
  }
  if (window.MutationObserver) {
    var mo = new MutationObserver(queue);
    var app = document.querySelector('.crm-app');
    var slot = document.querySelector('.chrome .side-slot');
    if (app) { mo.observe(app, { childList: true, subtree: true, characterData: true }); }
    if (slot) { mo.observe(slot, { childList: true, subtree: true, characterData: true }); }
  }
  if (!window.__pamK) {
    window.__pamK = true;
    document.addEventListener('keydown', function (ev) {
      if (!(ev.metaKey || ev.ctrlKey) || String(ev.key).toLowerCase() !== 'k') { return; }
      var input = document.querySelector('form.apple-search input[type="search"]');
      if (!input) { return; }
      ev.preventDefault();
      input.focus();
      input.select();
    });
  }
  /* Kundkortet är ett lager: pilen, Esc eller klick utanför stänger det (fliken sköter själva växlingen i app.js). */
  if (!window.__pamKcard) {
    window.__pamKcard = true;
    var tabOf = function () { return document.querySelector('[data-js="pam-board"] .pam-kcard-tab'); };
    var isOpen = function () {
      var board = document.querySelector('[data-js="pam-board"]');
      return !!board && !board.classList.contains('is-side-collapsed');
    };
    document.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest) { return; }
      if (t.closest('[data-js="pam-side-close"]')) {
        var tab = tabOf();
        if (tab && isOpen()) { tab.click(); }
        return;
      }
      if (!isOpen() || t.closest('.pam-side, .pam-kcard-tab, dialog')) { return; }
      var tb = tabOf();
      if (tb) { tb.click(); }
    });
    /* Capture + stopImmediatePropagation: första Esc stänger bara kundkortet, inte också den öppna påminnelsen (app.js). */
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape' || !isOpen() || document.querySelector('dialog[open]')) { return; }
      var tb = tabOf();
      if (tb) { ev.stopImmediatePropagation(); tb.click(); }
    }, true);
  }
})();
</script>

<?php
$nyThread = (string) ($_GET['ny'] ?? '') === '1' ? trim((string) ($_GET['thread'] ?? '')) : '';
$nyCustomer = '';
$nyAddress = '';
$nyPhone = '';
$nyEmail = '';
$nyPostal = '';
$nyCity = '';
$nyContactId = '';
$nyProduct = 'okand';
$nyCompany = '';
$nyAssignee = '';
$nyNote = '';
if ($nyThread !== '' && function_exists('flow_reminder_case_prefill')) {
    $nyPrefill = flow_reminder_case_prefill($nyThread);
    $nyCustomer = trim((string) ($nyPrefill['name'] ?? ''));
    $nyAddress = trim((string) ($nyPrefill['address'] ?? ''));
    $nyPhone = trim((string) ($nyPrefill['phone'] ?? ''));
    $nyEmail = trim((string) ($nyPrefill['email'] ?? ''));
    $nyPostal = trim((string) ($nyPrefill['postal'] ?? ''));
    $nyCity = trim((string) ($nyPrefill['city'] ?? ''));
    $nyContactId = trim((string) ($nyPrefill['contact_id'] ?? ''));
    $nyCompany = trim((string) ($nyPrefill['company'] ?? ''));
    $nyAssignee = trim((string) ($nyPrefill['assignee'] ?? ''));
    $nyNote = trim((string) ($nyPrefill['note'] ?? ''));
    $offered = trim((string) ($nyPrefill['product'] ?? ''));
    if ($offered !== '' && isset(flow_reminder_product_labels()[$offered])) {
        $nyProduct = $offered;
    }
}
// Kundkortets «+ Påminnelse» (?ny=1&kontakt=<id>, eller kn/ka/kt/ke från radens egna uppgifter). Bara läsning, förifyller formuläret.
if ($nyThread === '' && (string) ($_GET['ny'] ?? '') === '1') {
    $kkId = trim((string) ($_GET['kontakt'] ?? ''));
    $kkRow = $kkId !== '' && function_exists('flow_kontakt_get') ? flow_kontakt_get($kkId) : null;
    if (is_array($kkRow)) {
        $nyContactId = $kkId;
        $nyCustomer = function_exists('flow_kontakt_row_name') ? trim(flow_kontakt_row_name($kkRow)) : '';
        $nyPhone = function_exists('flow_kontakt_row_phone') ? trim(flow_kontakt_row_phone($kkRow)) : '';
        $nyEmail = function_exists('flow_kontakt_row_email') ? trim(flow_kontakt_row_email($kkRow)) : '';
        $nyAddress = trim((string) ($kkRow['street'] ?? ''));
        $nyPostal = trim((string) ($kkRow['postal_code'] ?? ''));
        $nyCity = trim((string) ($kkRow['city'] ?? ''));
    } else {
        $nyCustomer = trim((string) ($_GET['kn'] ?? ''));
        $nyAddress = trim((string) ($_GET['ka'] ?? ''));
        $nyPhone = trim((string) ($_GET['kt'] ?? ''));
        $nyEmail = trim((string) ($_GET['ke'] ?? ''));
    }
}
$createCompany = $nyThread !== '' && $nyCompany !== '' ? $nyCompany : $company;
$nyWho = $whoDefault;
if ($nyThread !== '') {
    $nyWho = $nyAssignee !== '' ? $nyAssignee : flow_reminder_who_me_name($createCompany);
}
?>
<dialog class="reminder-create" id="reminder-create"<?= $nyThread !== '' ? ' open' : '' ?>>
    <form class="reminder-create-form" method="post" action="<?= e($createAction) ?>" data-js="reminder-create-form">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="reminder.create">
        <input type="hidden" name="ui" value="1">
        <input type="hidden" name="kontakt_form" value="1">
        <input type="hidden" name="address" value="<?= e($nyAddress) ?>" data-js="reminder-create-address">
        <?php if ($nyThread !== ''): ?>
        <input type="hidden" name="thread_id" value="<?= e($nyThread) ?>">
        <input type="hidden" name="from_case" value="1">
        <input type="hidden" name="contact_id" value="<?= e($nyContactId) ?>">
        <?php endif; ?>
        <h2><?= $nyThread !== '' ? 'Skapa påminnelse' : 'Ny påminnelse' ?></h2>
        <label class="field">
            <span>Adress</span>
            <input type="text" name="title"<?= $nyThread === '' ? ' required' : '' ?> placeholder="Adress" autocomplete="street-address" data-js="reminder-create-title" value="<?= e($nyAddress) ?>">
        </label>
        <?php if ($nyThread !== ''): ?>
        <label class="field">
            <span>Postnummer</span>
            <input type="text" name="postal" inputmode="numeric" placeholder="Postnummer" autocomplete="postal-code" value="<?= e($nyPostal) ?>">
        </label>
        <label class="field">
            <span>Ort</span>
            <input type="text" name="ort" placeholder="Ort" autocomplete="address-level2" value="<?= e($nyCity) ?>">
        </label>
        <?php endif; ?>
        <label class="field">
            <span>Namn</span>
            <span class="kontakt-name-row">
                <input type="text" name="customer" placeholder="Namn" autocomplete="name" autocorrect="off" spellcheck="false" value="<?= e($nyCustomer) ?>">
                <?= function_exists('flow_kontakt_plus_button') ? flow_kontakt_plus_button() : '' ?>
            </span>
        </label>
        <?php if ($nyThread === ''): ?>
        <input type="hidden" name="contact_id" value="<?= e($nyContactId) ?>">
        <label class="field">
            <span>Postnummer</span>
            <input type="text" name="postal" inputmode="numeric" placeholder="Postnummer" autocomplete="postal-code" maxlength="6" value="<?= e($nyPostal) ?>">
        </label>
        <label class="field">
            <span>Ort</span>
            <input type="text" name="ort" placeholder="Ort" autocomplete="address-level2" value="<?= e($nyCity) ?>">
        </label>
        <?php endif; ?>
        <label class="field">
            <span>Telefon</span>
            <input type="tel" name="phone" placeholder="Telefon" autocomplete="tel" value="<?= e($nyPhone) ?>">
        </label>
        <p class="reminder-create-error" data-js="reminder-create-error" role="alert" hidden></p>
        <label class="field">
            <span>E-post</span>
            <input type="email" name="email" placeholder="E-post" autocomplete="email" value="<?= e($nyEmail) ?>">
        </label>
        <label class="field">
            <span>Anteckning</span>
            <textarea name="notes" rows="2" placeholder="Anteckning" data-js="grow-note"><?= e($nyNote) ?></textarea>
        </label>
        <label class="field">
            <span>Datum (valfritt, tomt = idag)</span>
            <input type="date" name="due_at" aria-required="false">
        </label>
        <?php if ($nyThread !== ''): ?>
        <p class="reminder-create-label">Produkt</p>
        <div class="chips" role="radiogroup" aria-label="Produkt">
            <?php foreach (flow_reminder_product_labels() as $code => $label): ?>
                <label class="chip-opt">
                    <input type="radio" name="product" value="<?= e($code) ?>"<?= $nyProduct === $code ? ' checked' : '' ?>>
                    <span><?= e($label) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <p class="reminder-create-label">Ansvarig</p>
        <?php foreach (flow_company_ids() as $coKey): ?>
            <?php $whoNames = flow_company_names($coKey); ?>
            <div class="chips reminder-create-who" data-company-who="<?= e($coKey) ?>"<?= $coKey !== $createCompany ? ' hidden' : '' ?>>
                <?php foreach ($whoNames as $name): ?>
                    <?php $whoOn = $coKey === $createCompany && $nyWho !== null && strcasecmp((string) $nyWho, $name) === 0; ?>
                    <label class="chip-opt">
                        <input type="radio" name="who" value="<?= e($name) ?>"<?= $whoOn ? ' checked' : '' ?><?= $coKey !== $createCompany ? ' disabled' : '' ?>>
                        <span><?= e($name) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <p class="reminder-create-label">Val</p>
        <div class="chips" role="group" aria-label="Val">
            <?php foreach (array_reverse(flow_company_labels(), true) as $coKey => $coLabel): ?>
            <label class="chip-opt">
                <input type="radio" name="company" value="<?= e((string) $coKey) ?>"<?= $createCompany === (string) $coKey ? ' checked' : '' ?>>
                <span><?= e($coLabel) ?></span>
            </label>
            <?php endforeach; ?>
        </div>
        <p class="reminder-create-label">Taggar</p>
        <div class="chips tag-chips">
            <?php foreach (flow_reminder_tag_choices() as $tag): ?>
                <label class="chip-opt">
                    <input type="checkbox" name="tags[]" value="<?= e($tag) ?>">
                    <span>#<?= e($tag) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="reminder-create-foot">
            <button type="button" class="reminder-create-cancel" data-js="reminder-create-close">Avbryt</button>
            <button type="submit" class="reminder-create-save">Spara</button>
        </div>
    </form>
</dialog>
<?= function_exists('flow_kontakt_create_dialog') ? flow_kontakt_create_dialog('reminder') : '' ?>
<?php
return ob_get_clean();
