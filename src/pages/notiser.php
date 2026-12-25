<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @var array $rows */
/** @var array $visible */
/** @var array $counts */
/** @var array $filter */
$rows = $rows ?? [];
$visible = $visible ?? $rows;
$counts = $counts ?? ['all' => count($rows), 'Aktiv' => 0, 'Av' => 0, 'Problem' => 0];
$filter = $filter ?? ['ch' => '', 'st' => '', 'q' => ''];
$filter['q'] = (string) ($filter['q'] ?? '');
$filter['flik'] = (string) ($filter['flik'] ?? 'notiser');
if (!in_array($filter['flik'], ['alla', 'notiser', 'offerter', 'bakat', 'nyhetsbrev'], true)) {
    $filter['flik'] = 'notiser';
}
$flik = (string) $filter['flik'];
if (!empty($offerSplit) && isset($offerRows) && is_array($offerRows)) {
    $mallRows = $offerRows;
    $reminderRows = $rows;
} else {
    $mallRows = [];
    $reminderRows = [];
    foreach ($rows as $row) {
        if (is_array($row) && function_exists('flow_notiser_is_offer_card') && flow_notiser_is_offer_card($row)) {
            $mallRows[] = $row;
        } else {
            $reminderRows[] = $row;
        }
    }
}
$offerAllowed = function_exists('flow_offert_utskick_allowed') && flow_offert_utskick_allowed();
$showNotiser = $showNotiser ?? ($flik !== 'offerter');
$showOffer = $showOffer ?? (!in_array($flik, ['notiser', 'bakat'], true) && $offerAllowed);
$showBakat = $showBakat ?? ($flik === 'bakat' && $offerAllowed);
$offerDenied = $offerDenied ?? (in_array($flik, ['offerter', 'bakat'], true) && !$offerAllowed);
$offerResult = $offerResult ?? null;
$offerPost = is_array($offerPost ?? null) ? $offerPost : [];
$postTo = flow_notiser_url(['flik' => $flik]);

/** Hidden-fält som följer med ett kort. Alltid med, även tomma, så att JS kan fylla i dem efter en sökning. */
$keep = static function (array $filter): string {
    $html = '';
    foreach (['ch', 'st', 'q', 'flik'] as $key) {
        $value = trim((string) ($filter[$key] ?? ''));
        $html .= '<input type="hidden" name="' . e($key) . '" value="' . e($value) . '">';
    }
    return $html;
};

$notisMatch = static function (array $row) use ($filter): bool {
    if (($filter['ch'] ?? '') !== '' && (string) ($row['channel'] ?? '') !== $filter['ch']) {
        return false;
    }
    if (($filter['st'] ?? '') !== '' && (string) ($row['status'] ?? '') !== $filter['st']) {
        return false;
    }

    return flow_notiser_search_match($row, (string) ($filter['q'] ?? ''));
};

ob_start();
if ($flik === 'alla' && function_exists('flow_utskick_hub_html')) {
    echo flow_utskick_hub_html($counts, $offerAllowed);

    return ob_get_clean();
}
if ($flik === 'nyhetsbrev' && function_exists('flow_nyhetsbrev_page')) {
    echo flow_nyhetsbrev_page();

    return ob_get_clean();
}
?>
<?php /* crm-app, apple-list och is-today ägs av Påminnelsernas skript. */ ?>
<div class="notis-page" data-set="flik" data-val="<?= e($flik) ?>">
    <header class="crm-top">
        <div class="crm-top-text">
            <p class="apple-eyebrow">Övrigt</p>
            <h1 class="crm-title">Utskick</h1>
        </div>
    </header>
    <?= function_exists('flow_utskick_flash_html') ? flow_utskick_flash_html() : '' ?>
    <?= function_exists('flow_utskick_nav') ? flow_utskick_nav($flik, $offerAllowed) : '' ?>

    <?php if ($showNotiser): ?>
    <div class="notis-notiser" data-notis-pane="notiser">
    <h2 class="notis-section">Notiser till slutkund</h2>
    <p class="notis-lead">Texten och PDF:en här är det som skickas nästa gång, från alla flöden. Platshållare byts ut vid utskicket.</p>

    <?php
    // Statusrad och kanalsiffror följer sök och kanal, inte status. Listan följer även status.
    $searchOnly = ['ch' => (string) ($filter['ch'] ?? ''), 'st' => '', 'q' => (string) $filter['q']];
    $notisListed = flow_notiser_filter($reminderRows, $searchOnly);
    $notisCounts = flow_notiser_counts($notisListed);
    $notisVisible = count(flow_notiser_filter($reminderRows, $filter));
    $chanCount = static function (string $channel) use ($reminderRows, $filter): int {
        return count(flow_notiser_filter($reminderRows, ['ch' => $channel, 'st' => '', 'q' => (string) $filter['q']]));
    };
    ?>
    <nav class="notis-stats" aria-label="Status">
        <?php foreach (['' => 'Alla', 'Aktiv' => 'Aktiv', 'Av' => 'Av', 'Problem' => 'Problem'] as $stKey => $stLabel): ?>
            <?php $stCount = $stKey === '' ? $notisCounts['all'] : $notisCounts[$stKey]; ?>
            <a class="notis-stat<?= ($filter['st'] ?? '') === $stKey ? ' is-on' : '' ?><?= $stKey === 'Problem' ? ' is-warn' : '' ?>" data-set="st" data-val="<?= e($stKey) ?>" href="<?= e(flow_notiser_url(array_merge($filter, ['st' => $stKey]))) ?>"><b data-notis-count="<?= e($stKey === '' ? 'all' : $stKey) ?>"><?= (int) $stCount ?></b><?= e($stLabel) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="notis-bar">
        <form class="notis-search" method="get" action="<?= e(flow_url('index.php')) ?>" role="search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></svg>
            <input type="search" name="q" value="<?= e($filter['q']) ?>" maxlength="80" placeholder="Sök i mallnamn och taggar, t.ex. «sol syd»" aria-label="Sök i mallnamn och taggar">
            <input type="hidden" name="p" value="utskick">
            <input type="hidden" name="flik" value="<?= e($flik) ?>">
            <input type="hidden" name="ch" value="<?= e((string) ($filter['ch'] ?? '')) ?>">
            <input type="hidden" name="st" value="<?= e((string) ($filter['st'] ?? '')) ?>">
        </form>
        <nav class="notis-seg" aria-label="Kanal">
            <?php foreach (['' => ['Alla', 'all'], 'mail' => ['Mejl', 'mail'], 'sms' => ['SMS', 'sms']] as $chKey => [$chLabel, $chCountKey]): ?>
                <a class="<?= ($filter['ch'] ?? '') === $chKey ? 'is-on' : '' ?>" data-set="ch" data-val="<?= e($chKey) ?>" href="<?= e(flow_notiser_url(array_merge($filter, ['ch' => $chKey]))) ?>"><?= e($chLabel) ?><i data-notis-chcount="<?= e($chCountKey) ?>"><?= (int) $chanCount($chKey) ?></i></a>
            <?php endforeach; ?>
        </nav>
        <span class="notis-res"><b data-notis-shown><?= (int) count($notisListed) ?></b> av <span data-notis-total><?= (int) count($reminderRows) ?></span> mallar</span>
    </div>

    <p class="notis-empty" data-notis-empty<?= $notisVisible === 0 ? '' : ' hidden' ?>>Inga mallar i det här urvalet.</p>

    <ul class="notis-list">
        <?php
        $useFilter = true;
        foreach ($reminderRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            echo (string) require dirname(__DIR__) . '/notiser_card.php';
        }
        ?>
    </ul>
    </div>
    <?php endif; ?>

    <?php if ($offerDenied): ?>
        <p class="notis-empty">Bara admin.</p>
    <?php endif; ?>
    <?php if ($showOffer && function_exists('flow_offert_utskick_html')): ?>
        <div class="notis-offer" data-notis-pane="offerter">
        <?= flow_offert_utskick_html(is_array($offerResult) ? $offerResult : null, $offerPost) ?>
        </div>
    <?php endif; ?>
    <?php if ($showOffer && $flik === 'offerter' && $mallRows !== []): ?>
        <ul class="notis-list" data-notis-svarsregler>
            <?php
            $useFilter = false;
            foreach ($mallRows as $row) {
                if (!is_array($row) || (string) ($row['id'] ?? '') !== 'svarsregler') {
                    continue;
                }
                echo (string) require dirname(__DIR__) . '/notiser_card.php';
            }
            ?>
        </ul>
    <?php endif; ?>
    <?php if ($showBakat && function_exists('flow_offert_utskick_bakat_html')): ?>
        <div class="notis-offer" data-notis-pane="bakat">
        <?= flow_offert_utskick_bakat_html(is_array($offerResult) ? $offerResult : null, $offerPost) ?>
        </div>
    <?php endif; ?>
</div>
<script>
(function () {
  var storeKey = 'flow-utskick-notis';
  var savedKeys = ['ch', 'st'];
  function currentPage() {
    return document.querySelector('.notis-page');
  }
  function hasOwn(obj, key) {
    return Object.prototype.hasOwnProperty.call(obj, key);
  }
  function readState(page) {
    var state = { flik: 'notiser', ch: '', st: '', q: '' };
    try {
      var now = new URL(location.href).searchParams;
      state.flik = now.get('flik') || (page && page.getAttribute('data-val')) || 'notiser';
      state.ch = now.get('ch') || '';
      state.st = now.get('st') || '';
      state.q = now.get('q') || '';
    } catch (e) {}
    state.fromUrl = state.ch !== '' || state.st !== '' || state.q !== '';
    if (!state.fromUrl) {
      try {
        var saved = JSON.parse(localStorage.getItem(storeKey) || '');
        if (saved && typeof saved === 'object') {
          savedKeys.forEach(function (key) {
            if (typeof saved[key] === 'string') state[key] = saved[key];
          });
        }
      } catch (e2) {}
    }
    return state;
  }
  function hrefFor(state) {
    var u = new URL(location.href);
    u.searchParams.set('p', 'utskick');
    u.searchParams.delete('co');
    u.searchParams.delete('pr');
    ['flik', 'ch', 'st', 'q'].forEach(function (key) {
      var value = (state[key] || '').toString();
      if (key === 'flik') value = value || 'notiser';
      if (value === '') u.searchParams.delete(key);
      else u.searchParams.set(key, value);
    });
    if (!u.searchParams.get('flik')) u.searchParams.set('flik', state.flik || 'notiser');
    return u.pathname + u.search;
  }
  // Vikning som FlowSearch.fold (å/ä/ö), på både sökord och kortets text. Körs efter debounce, inte per tangent.
  function foldText(s) {
    return window.FlowSearch ? window.FlowSearch.fold(s) : String(s || '').toLowerCase();
  }
  function textMatch(haystack, q) {
    var hay = foldText(haystack);
    var terms = foldText(q).split(/\s+/).filter(Boolean);
    for (var i = 0; i < terms.length; i++) {
      if (hay.indexOf(terms[i]) === -1) return false;
    }
    return true;
  }
  function paint(page, state) {
    var pane = page.querySelector('.notis-notiser');
    if (!pane) return;
    var cards = pane.querySelectorAll('.notis-card');
    var counts = { all: 0, Aktiv: 0, Av: 0, Problem: 0 };
    var chCounts = { all: 0, mail: 0, sms: 0 };
    var listed = 0;
    var shown = 0;
    cards.forEach(function (card) {
      var st = card.getAttribute('data-st') || '';
      var channel = card.getAttribute('data-ch') || '';
      var textOk = textMatch(card.getAttribute('data-q') || '', state.q);
      if (textOk) {
        chCounts.all += 1;
        if (hasOwn(chCounts, channel)) chCounts[channel] += 1;
      }
      var inFilter = textOk && (state.ch === '' || channel === state.ch);
      if (inFilter) {
        listed += 1;
        counts.all += 1;
        if (hasOwn(counts, st)) counts[st] += 1;
      }
      var on = inFilter && (state.st === '' || st === state.st);
      card.hidden = !on;
      if (on) shown += 1;
    });
    var empty = pane.querySelector('[data-notis-empty]');
    if (empty) empty.hidden = shown !== 0;
    ['all', 'Aktiv', 'Av', 'Problem'].forEach(function (key) {
      var node = pane.querySelector('[data-notis-count="' + key + '"]');
      if (node) node.textContent = String(counts[key] || 0);
    });
    ['all', 'mail', 'sms'].forEach(function (key) {
      var node = pane.querySelector('[data-notis-chcount="' + key + '"]');
      if (node) node.textContent = String(chCounts[key] || 0);
    });
    var shownNode = pane.querySelector('[data-notis-shown]');
    if (shownNode) shownNode.textContent = String(listed);
    var totalNode = pane.querySelector('[data-notis-total]');
    if (totalNode) totalNode.textContent = String(cards.length);
    page.querySelectorAll('.notis-notiser input[type="hidden"]').forEach(function (input) {
      if (hasOwn(state, input.name)) {
        input.value = (state[input.name] || '').toString();
      }
    });
    pane.querySelectorAll('a[data-set]').forEach(function (link) {
      var key = link.getAttribute('data-set') || '';
      var val = link.getAttribute('data-val') || '';
      var same = (state[key] || '') === val;
      link.classList.toggle('is-on', same);
      var next = { flik: state.flik, ch: state.ch, st: state.st, q: state.q };
      next[key] = val;
      link.href = hrefFor(next);
    });
    try {
      localStorage.setItem(storeKey, JSON.stringify({ ch: state.ch, st: state.st }));
    } catch (e) {}
  }
  // Gemensam sökkomponent: debounce och URL efter pausen. Kopplas en gång per sökfält.
  function attachSearch(page) {
    var input = page.querySelector('.notis-search input[name="q"]');
    if (!input || input.__fsAttached || !window.FlowSearch) return;
    input.__fsAttached = true;
    window.FlowSearch.attach(input, {
      minLen: 1,
      debounce: 180,
      url: false,
      onLocal: function (needle, raw) {
        var state = page.__flowNotisState || readState(page);
        state.q = String(raw || '').trim();
        state.fromUrl = true;
        page.__flowNotisState = state;
        paint(page, state);
      },
      onUrl: function (q) {
        var state = page.__flowNotisState || readState(page);
        state.q = String(q || '').trim();
        try {
          history.replaceState({ flowShell: 1 }, '', hrefFor(state));
        } catch (e) {}
      }
    });
  }
  function boot() {
    var page = currentPage();
    if (!page || !page.querySelector('.notis-notiser')) return;
    var state = readState(page);
    page.__flowNotisState = state;
    paint(page, state);
    try {
      if (!state.fromUrl && (state.ch || state.st)) history.replaceState({ flowShell: 1 }, '', hrefFor(state));
    } catch (e2) {}
    if (window.FlowSearch) attachSearch(page);
    else document.addEventListener('DOMContentLoaded', function () { attachSearch(page); });
  }
  if (!window.__flowUtskickFilter) {
    window.__flowUtskickFilter = true;
    document.addEventListener('click', function (event) {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      var page = currentPage();
      if (!page || !page.querySelector('.notis-notiser')) return;
      var node = event.target;
      if (node && node.nodeType === 3) node = node.parentNode;
      var a = node && node.closest ? node.closest('a[data-set]') : null;
      if (!a || !page.contains(a)) return;
      var state = page.__flowNotisState || readState(page);
      var key = a.getAttribute('data-set') || '';
      if (key !== 'ch' && key !== 'st') return;
      var val = a.getAttribute('data-val') || '';
      state[key] = (state[key] || '') === val && val !== '' ? '' : val;
      state.fromUrl = true;
      page.__flowNotisState = state;
      paint(page, state);
      try {
        history.pushState({ flowShell: 1 }, '', hrefFor(state));
      } catch (e) {}
      event.preventDefault();
      event.stopImmediatePropagation();
    }, true);
  }
  boot();
})();
</script>
<?php
return ob_get_clean();
