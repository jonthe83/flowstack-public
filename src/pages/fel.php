<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @var array $entries */
/** @var string|null $flash */
/** @var string|null $error */
$entries = $entries ?? [];
$felFlik = function_exists('flow_fel_active_flik')
    ? flow_fel_active_flik((string) ($felPage ?? ($_GET['p'] ?? 'fel')))
    : ((string) ($_GET['flik'] ?? 'logg') === 'bugg' ? 'bugg' : 'logg');
if (!in_array($felFlik, ['logg', 'bugg', 'db'], true)) {
    $felFlik = 'logg';
}
$felQuery = function_exists('flow_fel_query_from_request')
    ? flow_fel_query_from_request($_GET)
    : ['typ' => '', 'tid' => '', 'dub' => '', 'q' => '', 'niva' => 'rod'];
$felTypes = function_exists('flow_fel_types') ? flow_fel_types($entries) : [];
$felEmbedded = true;
$company = function_exists('flow_selected_company') ? flow_selected_company() : '';
$loggHref = function_exists('flow_fel_url')
    ? flow_fel_url(array_merge($felQuery, ['flik' => 'logg', 'co' => $company]))
    : flow_url('index.php?p=fel&flik=logg');
$buggHref = function_exists('flow_fel_url')
    ? flow_fel_url(['flik' => 'bugg', 'co' => $company])
    : flow_url('index.php?p=fel&flik=bugg');
$felIsAdmin = function_exists('flow_is_admin') && flow_is_admin();
$felSeeLogg = $felIsAdmin || (function_exists('flow_demo_open_active') && flow_demo_open_active()); // demogästen ser kundvyn av loggen
$felOwnMenu = function_exists('flow_ext_has') && flow_ext_has('menu_items'); // Flow behåller sina texter
$felTitle = !$felSeeLogg && !$felOwnMenu ? 'Felanmälan' : 'Fel och buggar';
$dbHref = function_exists('flow_fel_url')
    ? flow_fel_url(['flik' => 'db', 'co' => $company])
    : flow_url('index.php?p=fel&flik=db');
$tidOptions = [
    '' => 'All tid',
    '1h' => 'Senaste timmen',
    '24h' => '24 timmar',
    '7d' => '7 dagar',
    '30d' => '30 dagar',
];
$nivaCounts = function_exists('flow_fel_niva_counts') ? flow_fel_niva_counts($entries) : ['rod' => 0, 'gul' => 0, 'gron' => 0];
$nivaOptions = [
    'rod' => 'Röd (' . (int) $nivaCounts['rod'] . ')',
    'gul' => 'Gul (' . (int) $nivaCounts['gul'] . ')',
    'gron' => 'Grön (' . (int) $nivaCounts['gron'] . ')',
    'alla' => 'Alla (' . (int) array_sum($nivaCounts) . ')',
];
$dubOptions = [
    '' => 'Alla',
    '1' => 'Bara dubbletter',
    '0' => 'Enstaka',
];

ob_start();
?>
<div class="links-page logg-page bugg-page fel-page">
    <h1><?= e($felTitle) ?></h1>
    <?php if ($felSeeLogg || $felOwnMenu): /* icke-admin ser aldrig Fellogg eller Databas; kund med egen meny (Flow) behåller fliken Rapportera bugg */ ?>
    <nav class="fel-tabs" aria-label="Fel och buggar">
        <?php if ($felSeeLogg): ?>
        <a class="fel-tab<?= $felFlik === 'logg' ? ' is-on' : '' ?>" href="<?= e($loggHref) ?>"<?= $felFlik === 'logg' ? ' aria-current="page"' : '' ?>>Fellogg</a>
        <?php endif; ?>
        <a class="fel-tab<?= $felFlik === 'bugg' ? ' is-on' : '' ?>" href="<?= e($buggHref) ?>"<?= $felFlik === 'bugg' ? ' aria-current="page"' : '' ?>><?= $felOwnMenu ? 'Rapportera bugg' : 'Felanmälan' ?></a>
        <?php if ($felIsAdmin && function_exists('flow_status_scope') && flow_status_scope()['platform']): ?>
        <a class="fel-tab<?= $felFlik === 'db' ? ' is-on' : '' ?>" href="<?= e($dbHref) ?>"<?= $felFlik === 'db' ? ' aria-current="page"' : '' ?>>Databas</a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>

    <?php if ($felFlik === 'db'): ?>
        <?php
        $dbHtml = require __DIR__ . '/db_storlek.php';
        echo is_string($dbHtml) ? $dbHtml : '';
        ?>
    <?php elseif ($felFlik === 'bugg'): ?>
        <?php
        $buggHtml = require __DIR__ . '/bugg.php';
        echo is_string($buggHtml) ? $buggHtml : '';
        ?>
    <?php else: ?>
        <?php
        $felStatusHtml = require __DIR__ . '/fel_status.php';
        echo is_string($felStatusHtml) ? $felStatusHtml : '';
        $felPlatform = function_exists('flow_status_scope') && flow_status_scope()['platform']; // kundväljaren finns bara för plattformsadmin
        $felKund = $felPlatform && function_exists('flow_status_tenant_filter') ? flow_status_tenant_filter($_GET) : 0;
        $felPdo = $felPlatform ? flow_status_pdo() : null;
        $felKunder = $felPdo instanceof PDO ? (new FlowTenantsRepository($felPdo))->namesById() : [];
        ?>
        <?php if (!$felPlatform): /* kundvyn: bara röda fel ≤48 h, GET vidgar aldrig, så Nivå och Tid visas inte */ ?>
            <p class="logg-meta"><?= e(flow_copy('Röda fel, senaste 48 timmarna.', 'Fel de senaste 48 timmarna.')) ?></p>
        <?php endif; ?>
        <?php if ($felPlatform): /* filter och statistik är plattformsdata: kunden får inget formulär alls */ ?>
        <form class="fel-filters" method="get" action="<?= e(flow_url('index.php')) ?>" data-fel-filter>
            <input type="hidden" name="p" value="fel">
            <input type="hidden" name="flik" value="logg">
            <?php if ($company !== ''): ?>
                <input type="hidden" name="co" value="<?= e($company) ?>">
            <?php endif; ?>
            <?php if ($felPlatform): ?>
            <label class="field">
                <span>Kund</span>
                <select name="kund">
                    <option value="">Alla</option>
                    <?php foreach ($felKunder as $kid => $kname): ?>
                        <option value="<?= (int) $kid ?>"<?= $felKund === (int) $kid ? ' selected' : '' ?>><?= e((string) $kname) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>Nivå</span>
                <select name="niva">
                    <?php foreach ($nivaOptions as $value => $label): ?>
                        <option value="<?= e((string) $value) ?>"<?= ($felQuery['niva'] ?? 'rod') === (string) $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>Tid</span>
                <select name="tid">
                    <?php foreach ($tidOptions as $value => $label): ?>
                        <?php $value = (string) $value; ?>
                        <option value="<?= e($value) ?>"<?= ($felQuery['tid'] ?? '') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label class="field">
                <span>Typ</span>
                <select name="typ">
                    <option value="">Alla</option>
                    <?php foreach ($felTypes as $type): ?>
                        <option value="<?= e($type) ?>"<?= ($felQuery['typ'] ?? '') === $type ? ' selected' : '' ?>><?= e($type) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>Dubbletter</span>
                <select name="dub">
                    <?php foreach ($dubOptions as $value => $label): ?>
                        <?php $value = (string) $value; ?>
                        <option value="<?= e($value) ?>"<?= ($felQuery['dub'] ?? '') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field fel-search">
                <span>Sök</span>
                <input type="search" name="q" value="<?= e((string) ($felQuery['q'] ?? '')) ?>" placeholder="Meddelande, typ, fil" maxlength="80" enterkeyhint="search">
            </label>
            <button class="btn" type="submit">Filtrera</button>
        </form>
        <?php endif; ?>
        <?php if ($felPlatform): ?>
            <?php if (isset($_GET['rensat'])): ?><p class="flash" role="status"><?= (int) $_GET['rensat'] ?> fel raderades från loggen.</p><?php endif; ?>
            <div class="fel-purge">
                <form method="post" action="<?= e(flow_url('index.php')) ?>">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="fel.purge">
                    <input type="hidden" name="mode" value="7d">
                    <button class="btn" type="submit">Ta bort äldre än 7 dagar</button>
                </form>
                <form method="post" action="<?= e(flow_url('index.php')) ?>" onsubmit="return confirm('Töm hela felloggen för alla kunder? Alla fel raderas, inte bara de äldre än 7 dagar. Det går inte att ångra.')">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="fel.purge">
                    <input type="hidden" name="mode" value="all">
                    <button class="btn btn-danger" type="submit">Töm loggen helt</button>
                </form>
            </div>
        <?php endif; ?>
        <?php
        $loggHtml = require __DIR__ . '/logg.php';
        echo is_string($loggHtml) ? $loggHtml : '';
        ?>
        <?php if ($felPlatform): ?>
        <script>
        (function () {
          var form = document.querySelector('[data-fel-filter]');
          var list = document.querySelector('[data-fel-list]');
          if (!form || !list) { return; }
          var rows = [].slice.call(list.querySelectorAll('[data-fel-row]'));
          var empty = document.querySelector('[data-fel-empty]');
          var kundStart = form.elements.kund ? String(form.elements.kund.value) : '';
          function val(name) {
            var el = form.elements[name];
            return el ? String(el.value || '') : '';
          }
          function timeOk(iso, tid) {
            if (!tid) { return true; }
            var parsed = Date.parse(String(iso || '').replace(' ', 'T'));
            if (!parsed) { return false; }
            var span = { '1h': 3600000, '24h': 86400000, '7d': 604800000, '30d': 2592000000 }[tid];
            if (!span) { return true; }
            var now = Date.now();
            return parsed >= (now - span) && parsed <= (now + 120000);
          }
          // Vikt sökning (FlowSearch.fold, så "hq" hittar "Huvudkontor"). Sökattributet vikas en gång per rad.
          function fold(str) { return window.FlowSearch ? window.FlowSearch.fold(str) : String(str || '').toLowerCase(); }
          function apply() {
            var typ = val('typ');
            var tid = val('tid');
            var dub = val('dub');
            var q = fold(val('q'));
            var niva = val('niva') || 'rod';
            var shown = 0;
            rows.forEach(function (row) {
              var count = parseInt(row.getAttribute('data-count') || '1', 10);
              var ok = true;
              if (niva !== 'alla' && row.getAttribute('data-niva') !== niva) { ok = false; }
              if (typ && row.getAttribute('data-surface') !== typ) { ok = false; }
              if (ok && dub === '1' && count < 2) { ok = false; }
              if (ok && dub === '0' && count > 1) { ok = false; }
              if (ok && !timeOk(row.getAttribute('data-time') || '', tid)) { ok = false; }
              if (ok && q) {
                if (row._fsSearch === undefined) { row._fsSearch = fold(row.getAttribute('data-search') || ''); }
                if (row._fsSearch.indexOf(q) === -1) { ok = false; }
              }
              row.hidden = !ok;
              if (ok) { shown++; }
            });
            if (empty) {
              empty.hidden = shown !== 0;
              if (shown === 0 && rows.length) { empty.textContent = 'Inget matchar filtret.'; }
            }
          }
          // URL-state skrivs bara när filtret ändrats (efter debounce för skrivning, direkt för menyer).
          function writeUrl() {
            try {
              var params = new URLSearchParams(location.search);
              params.set('p', 'fel');
              params.set('flik', 'logg');
              ['kund', 'niva', 'typ', 'tid', 'dub', 'q'].forEach(function (name) {
                var value = val(name);
                if (value) { params.set(name, value); } else { params.delete(name); }
              });
              history.replaceState(null, '', location.pathname + '?' + params.toString());
            } catch (e) {}
          }
          var qEl = form.elements.q;
          var attachSearch = function () {
            window.FlowSearch.attach(qEl, { minLen: 1, debounce: 180, url: false, onLocal: apply, onUrl: writeUrl });
          };
          if (qEl) { if (window.FlowSearch) attachSearch(); else document.addEventListener('DOMContentLoaded', attachSearch); }
          // Kundfiltret hämtas på servern (flow_fellogg_rows): ändrat kundval laddar om sidan.
          form.addEventListener('change', function (event) {
            if (event.target && event.target.name === 'kund') { form.submit(); return; }
            apply(); writeUrl();
          });
          form.addEventListener('submit', function (event) {
            if (form.elements.kund && String(form.elements.kund.value) !== kundStart) { return; }
            event.preventDefault();
            apply();
            writeUrl();
          });
        })();
        </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php
return ob_get_clean();
