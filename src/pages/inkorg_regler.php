<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/inkorg_section.php';

$GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] = 1;
$GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = 1;

if (function_exists('flow_inkorg_review_threshold_migrate')) {
    flow_inkorg_review_threshold_migrate();
}
$reviewMin = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
$rules = flow_inkorg_rules_ordered();
$editId = (string) ($_GET['edit'] ?? '');
$edit = null;
foreach ($rules as $r) {
    if (($r['id'] ?? '') === $editId) {
        $edit = $r;
    }
}
$advMode = !empty($_GET['adv']);
// Enkel regel redigeras och skapas på raden i huvudlistan; allt annat i den fulla redigeraren under Avancerat.
$prefill = null;
$prefillAdv = null;
if ($edit !== null) {
    if (!$advMode && flow_inkorg_rule_is_simple($edit)) {
        $prefill = $edit;
    } else {
        $prefillAdv = $edit;
    }
} elseif (!empty($_GET['ny'])) {
    $newRule = [
        'id' => '', 'name' => (string) ($_GET['name'] ?? ''), 'match' => 'all',
        'conditions' => [['field' => (string) ($_GET['field'] ?? 'from'), 'header' => '', 'op' => (string) ($_GET['op'] ?? 'contains'), 'value' => (string) ($_GET['value'] ?? '')]],
        'type' => (string) ($_GET['type'] ?? ''), 'action' => (string) ($_GET['act'] ?? 'arkivera'), 'priority' => (int) ($_GET['priority'] ?? 4),
        'confidence' => 100, 'product' => (string) ($_GET['type'] ?? '') === 'Ny lead', 'lead_sender' => false,
    ];
    if (!$advMode && flow_inkorg_cond_is_simple($newRule['conditions'][0])) {
        $prefill = $newRule;
    } else {
        $prefillAdv = $newRule;
    }
}
if ($prefillAdv !== null) {
    $prefillAdv['conditions'][] = ['field' => '', 'header' => '', 'op' => 'contains', 'value' => ''];
}
$advOpen = $prefillAdv !== null || (string) ($_GET['lista'] ?? '') !== '';
$fields = flow_inkorg_rule_fields();
$ops = flow_inkorg_rule_ops();
$post = e(flow_url('index.php?p=inkorg-regler'));
$lists = flow_inkorg_lists();
$listNames = function (string $ids) use ($lists): string {
    return implode('/', array_map(fn($id) => preg_replace('/^Produkt:\s*/u', '', (string) ($lists[$id]['name'] ?? $id . ' (saknas)')), flow_inkorg_word_list($ids)));
};
$refineText = fn(string $refine, string $type): string => match ($refine) {
    'lead' => flow_copy('Lead-källa · Grok väljer produkt', 'Lead-källa · automatiken väljer produkt'),
    'information' => flow_copy('Information · Grok avgör om svar behövs', 'Information · automatiken avgör om svar behövs'),
    default => $type,
};
$desc = function (array $r) use ($fields, $ops, $listNames, $reviewMin, $refineText): string {
    $parts = [];
    foreach ($r['conditions'] as $c) {
        $v = (string) $c['value'];
        $what = mb_strtolower($c['field'] === 'header' ? 'mejlhuvudet ' . $c['header'] : ($fields[$c['field']] ?? $c['field']));
        $p = flow_inkorg_word_list($v);
        $parts[] = match ($c['op']) {
            'exists' => $what . ' finns',
            'in_list' => $what . ' nämner ' . $listNames($v),
            'not_in_list' => $what . ' nämner inte ' . $listNames($v),
            'dominant' => count($p) >= 4 ? 'mer ' . $listNames($p[0]) . ' än ' . $listNames($p[1]) . ' (minst ' . $p[2] . ', ' . $p[3] . ' gånger fler)' : $v,
            default => $what . ' ' . ($ops[$c['op']] ?? $c['op']) . ' «' . (mb_strlen($v) > 60 ? mb_substr($v, 0, 59) . '…' : $v) . '»',
        };
    }
    $tagNames = implode(', ', array_map(fn($t) => (string) (flow_inkorg_tags()[$t]['name'] ?? $t), (array) ($r['add_tags'] ?? [])));
    if (($r['type'] ?? '') === '') {
        return 'Om ' . implode($r['match'] === 'any' ? ' ELLER ' : ' OCH ', $parts) . ' → etikett ' . $tagNames . ', fortsätter till nästa regel';
    }
    $type = $refineText((string) ($r['refine'] ?? ''), flow_inkorg_type_new((string) $r['type']));
    return 'Om ' . implode($r['match'] === 'any' ? ' ELLER ' : ' OCH ', $parts) . ' → ' . $type
        . ((int) $r['confidence'] < $reviewMin ? ', till «Behöver granskas»' : '')
        . ($tagNames !== '' ? ', etikett ' . $tagNames : '') . (!empty($r['assign']) ? ', tilldela ' . (flow_inkorg_staff()[$r['assign']] ?? $r['assign']) : '') . (!empty($r['continue']) ? ', fortsätter till nästa regel' : '');
};

// Kundens egna delar av sidan (krokarna templates och catalog). En kund utan dem får en neutral Regler-sida.
$regelEgna = is_callable(flow_ext_template('inkorg_rule_lines'));
$regelProdukter = flow_ext_template('inkorg_product_labels');
$regelProdukter = is_array($regelProdukter) ? $regelProdukter : [];
$advCount = count(array_filter($rules, fn($r) => !flow_inkorg_rule_is_simple($r)));

ob_start();
?>
<div class="rg-wrap apple-app">
<?= flow_inkorg_sidebar_html('', 'inkorg-regler') ?>
<div class="inkorg-page regler-page">
<a class="rg-back" href="<?= e(flow_url('index.php?p=inkorg')) ?>">← Inkorg</a>
<header class="crm-top">
    <div class="crm-top-text">
        <?php $regelBox = function_exists('flow_inkorg_box') ? flow_inkorg_box() : 'hq'; ?>
        <?php if ($regelEgna): ?><p class="apple-eyebrow"><?= e((string) (((array) flow_ext_template('inkorg_company_labels'))[$regelBox] ?? '')) ?></p>
<?php endif; ?>
        <h1 class="crm-title">Regler</h1>
    </div>
</header>
<p class="ink-muted rg-lead">Reglerna körs uppifrån och ned innan <?= e(flow_copy('Grok', 'automatiken')) ?> läser mejlet. Första regeln som matchar bestämmer kategorin. Matchar ingen regel <?= e(flow_copy('klassar Grok mejlet.', 'sorterar automatiken mejlet.')) ?></p>
<?php
$regelFlash = (isset($flash) && is_string($flash) && $flash !== '') ? $flash : (isset($_GET['flash']) ? (string) $_GET['flash'] : null);
if (function_exists('flow_flash_text')) {
    $regelFlash = flow_flash_text(is_string($regelFlash) ? $regelFlash : null);
}
?>
<?= flow_flash_html(is_string($regelFlash) ? $regelFlash : null) ?>
<?= flow_error_html($error ?? null) ?>
<?php
$sfLabels = ['from' => 'Avsändare', 'subject' => 'Ämne', 'body' => 'Text', 'domain' => 'Domän'];
$sfOps = array_intersect_key($ops, ['contains' => 1, 'equals' => 1]);
$sfTypes = [];
foreach (flow_inkorg_types() as $sfG => $sfTs) {
    if ($sfG !== 'Oklassad') {
        $sfTypes = array_merge($sfTypes, $sfTs);
    }
}
$sfAutoName = function (array $r) use ($fields): string {
    $c = $r['conditions'][0] ?? [];
    return mb_substr(($fields[$c['field'] ?? ''] ?? '') . ' ' . ($c['value'] ?? ''), 0, 80);
};
$sfSentence = function (array $r) use ($sfLabels, $ops, $reviewMin, $refineText): string {
    $parts = [];
    foreach ($r['conditions'] as $c) {
        $parts[] = ($sfLabels[$c['field']] ?? $c['field']) . ' ' . ($ops[$c['op']] ?? $c['op']) . ' «' . (mb_strlen((string) $c['value']) > 60 ? mb_substr((string) $c['value'], 0, 59) . '…' : (string) $c['value']) . '»';
    }
    return implode($r['match'] === 'any' ? ' ELLER ' : ' OCH ', $parts) . ' → ' . $refineText((string) ($r['refine'] ?? ''), flow_inkorg_type_new((string) $r['type']))
        . ((int) $r['confidence'] < $reviewMin ? ', till «Behöver granskas»' : '');
};
$sfForm = function (array $p) use ($post, $sfLabels, $sfOps, $sfTypes, $sfAutoName, $refineText): void {
    $conds = $p['conditions'] ?: [['field' => 'from', 'op' => 'contains', 'value' => '']];
    $conds[] = ['field' => 'from', 'op' => 'contains', 'value' => '', 'extra' => true];
    $labels = $sfLabels;
    $labels['domain'] = 'Domän (med underdomäner)';
    $autoName = ($p['id'] ?? '') !== '' && (string) $p['name'] === $sfAutoName($p) ? '' : (string) ($p['name'] ?? '');
    $curType = flow_inkorg_type_new((string) ($p['type'] ?? ''));
    $curRefine = (string) ($p['refine'] ?? '');
    ?>
<form class="rg-rule-form" method="post" action="<?= $post ?>" data-rg-simple>
    <?= flow_csrf_field() ?>
    <input type="hidden" name="action" value="inkorg.rule_save">
    <input type="hidden" name="id" value="<?= e((string) ($p['id'] ?? '')) ?>">
    <input type="hidden" name="name" value="<?= e($autoName) ?>">
    <input type="hidden" name="confidence" value="<?= (int) ($p['confidence'] ?? 100) ?>">
    <div class="rg-conds">
        <?php foreach ($conds as $ci => $c): ?>
        <div class="rg-cond"<?= !empty($c['extra']) ? ' data-rg-extra' : '' ?>>
            <select name="c_field[]" aria-label="Fält"><?php foreach ($labels as $k => $v): ?><option value="<?= e($k) ?>"<?= ($c['field'] ?? '') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
            <input type="hidden" name="c_header[]" value="">
            <select name="c_op[]" aria-label="Jämförelse"><?php foreach ($sfOps as $k => $v): ?><option value="<?= e($k) ?>"<?= ($c['op'] ?? '') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
            <input type="text" name="c_value[]" value="<?= e((string) ($c['value'] ?? '')) ?>" aria-label="Värde" placeholder="<?= e(flow_copy('leverantor.se eller namn@example.se', 'leverantör.se eller namn@example.se')) ?>" maxlength="6000">
            <?php if ($ci === 0): ?>
            <span class="rg-arrow" aria-hidden="true">→</span>
            <select name="type" required aria-label="Kategori"><option value="">(välj kategori)</option><?php foreach ($sfTypes as $t): ?><option value="<?= e($t) ?>"<?= $curType === $t && $curRefine === '' ? ' selected' : '' ?>><?= e($t === 'Skräp' ? 'Skräp (spam)' : $t) ?></option><?php endforeach; ?><option value="refine:lead"<?= $curRefine === 'lead' ? ' selected' : '' ?>>Lead-källa (<?= e(flow_copy('Grok', 'automatiken')) ?> väljer produkt)</option><option value="refine:information"<?= $curRefine === 'information' ? ' selected' : '' ?>>Information (<?= e(flow_copy('Grok', 'automatiken')) ?> avgör om svar behövs)</option></select>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="rg-rule-line">
        <button class="rg-ghost" type="button" data-rg-addcond hidden>+ villkor</button>
        <label class="rg-inline">Villkor
            <select name="match"><option value="all"<?= ($p['match'] ?? 'all') === 'all' ? ' selected' : '' ?>>Alla ska stämma (OCH)</option><option value="any"<?= ($p['match'] ?? '') === 'any' ? ' selected' : '' ?>>Något ska stämma (ELLER)</option></select>
        </label>
    </div>
    <div class="rg-rule-line">
        <button class="rg-rule-save" type="submit">Spara regel</button>
        <a class="rg-ghost" href="<?= $post ?>#regler">Avbryt</a>
        <a class="rg-ghost" href="<?= e(flow_url(($p['id'] ?? '') !== '' ? 'index.php?p=inkorg-regler&edit=' . rawurlencode((string) $p['id']) . '&adv=1' : 'index.php?p=inkorg-regler&ny=1&adv=1')) ?>#regler-avancerat">Fler val</a>
    </div>
</form>
    <?php
};
?>
<section class="rg-rules" id="regler">
<h2 class="rg-h">Regler <span class="rg-count"><?= count($rules) ?></span></h2>
<?php if ($prefill !== null && ($prefill['id'] ?? '') === ''): ?>
<div class="rc rg-rule-new"><?php $sfForm($prefill); ?></div>
<?php elseif (!$rules && flow_copy_core()): ?>
<div class="empty-first"><p><strong>Du har inga regler än.</strong></p><p>Automatiken sorterar redan alla mejl. Lägg bara till en regel om något alltid ska behandlas likadant.</p><a class="rg-save" href="<?= e(flow_url('index.php?p=inkorg-regler&ny=1')) ?>#regler">Lägg till din första regel</a></div>
<?php else: ?>
<p style="margin:0"><a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&ny=1')) ?>#regler">Lägg till regel</a></p>
<?php endif; ?>
<?php if (!$rules && !flow_copy_core()): ?><p class="rc ink-muted" style="margin:0">Inga regler. <?= e(flow_copy('Grok klassar allt', 'Automatiken sorterar allt')) ?> utifrån instruktionen. Lägg bara till en regel om något alltid ska behandlas likadant.</p><?php endif; ?>
<ol class="regel-list rg-rule-list">
    <?php foreach ($rules as $i => $r):
        $isSimple = flow_inkorg_rule_is_simple($r);
        $editingHere = $prefill !== null && ($prefill['id'] ?? '') === (string) $r['id'];
    ?>
    <li class="rc<?= empty($r['enabled']) ? ' is-off' : '' ?>" data-rule="<?= e((string) $r['id']) ?>" data-conds="<?= e((string) json_encode(['match' => $r['match'] ?? 'all', 'conditions' => $r['conditions'] ?? []], JSON_UNESCAPED_UNICODE)) ?>">
        <?php if ($editingHere): $sfForm($prefill); else: ?>
        <div class="rc-t">
            <span class="regel-nr">#<?= $i + 1 ?></span>
            <?php if ($isSimple): ?>
            <b class="rc-name rg-sentence"><?= e($sfSentence($r)) ?></b>
            <?php else: ?>
            <b class="rc-name"><span class="ink-label">Avancerad</span> <?= !empty($r['builtin']) ? '<span class="ink-label">Inbyggd</span> ' : '' ?><?= !empty($r['lead_sender']) ? '<span class="ink-label">Leadavsändare</span> ' : '' ?><?= e((string) $r['name']) ?></b>
            <?php endif; ?>
            <span class="regel-actions">
                <button class="rg-ghost" type="button" data-rule-run>Testa mot mejl</button>
                <?php if ($isSimple): ?>
                <a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&edit=' . rawurlencode((string) $r['id']))) ?>#regler">Redigera</a>
                <a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&edit=' . rawurlencode((string) $r['id']) . '&adv=1')) ?>#regler-avancerat">Fler val</a>
                <?php else: ?>
                <a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&edit=' . rawurlencode((string) $r['id']) . '&adv=1')) ?>#regler-avancerat">Redigera</a>
                <?php endif; ?>
                <?php foreach ([[-1, '↑', 'Flytta upp'], [1, '↓', 'Flytta ned']] as [$dir, $sym, $lbl]): ?>
                <form method="post" action="<?= $post ?>"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.rule_move"><input type="hidden" name="id" value="<?= e((string) $r['id']) ?>"><input type="hidden" name="dir" value="<?= $dir ?>"><button class="rg-ghost" type="submit" aria-label="<?= e($lbl) ?>"><?= $sym ?></button></form>
                <?php endforeach; ?>
                <form method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort regeln?')"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.rule_delete"><input type="hidden" name="id" value="<?= e((string) $r['id']) ?>"><button class="rg-del" type="submit">Ta bort</button></form>
                <form method="post" action="<?= $post ?>"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.rule_toggle"><input type="hidden" name="id" value="<?= e((string) $r['id']) ?>"><button class="rg-tog<?= empty($r['enabled']) ? ' is-off' : '' ?>" type="submit" role="switch" aria-checked="<?= empty($r['enabled']) ? 'false' : 'true' ?>" aria-label="<?= empty($r['enabled']) ? 'Slå på' : 'Stäng av' ?>" title="På/av"></button></form>
            </span>
        </div>
        <?php if (!$isSimple): ?><div class="regel-desc rc-sent"><?= e($desc($r)) ?></div><?php endif; ?>
        <div class="rc-test" data-rule-out aria-live="polite" hidden></div>
        <?php endif; ?>
    </li>
    <?php endforeach; ?>
</ol>
</section>
<script>
document.querySelectorAll('[data-rule-run]').forEach(function (b) {
  b.addEventListener('click', function () {
    var li = b.closest('.rc'), out = li.querySelector('[data-rule-out]'), d = JSON.parse(li.dataset.conds || '{}'), fd = new FormData();
    if (!out.hidden && out.dataset.done) { out.hidden = true; out.dataset.done = ''; return; }
    fd.set('_csrf', (document.querySelector('input[name=_csrf]') || {}).value || '');
    fd.set('action', 'inkorg.rule_test'); fd.set('match', d.match || 'all');
    (d.conditions || []).forEach(function (c) { fd.append('c_field[]', c.field || ''); fd.append('c_header[]', c.header || ''); fd.append('c_op[]', c.op || ''); fd.append('c_value[]', c.value || ''); });
    out.hidden = false; out.textContent = 'Testar mot befintliga mejl…';
    fetch('<?= $post ?>'.replace(/&amp;/g, '&') + '&format=json', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        var row = j.row || {}; out.dataset.done = '1';
        if (j.ok === false || row.count === undefined) { out.textContent = j.error || j.message || 'Kunde inte testa.'; return; }
        out.innerHTML = '';
        var h = document.createElement('b'); h.textContent = 'Träffar ' + row.count + ' av ' + row.total + ' mejl'; out.appendChild(h);
        row.hits.forEach(function (x) { var a = document.createElement('a'); a.href = 'index.php?p=inkorg&id=' + encodeURIComponent(x.thread); a.textContent = '· ' + (x.subject || '(ingen rubrik)') + ' – ' + x.from + ' (nu: ' + x.type + ')'; out.appendChild(a); });
        var n = document.createElement('div'); n.className = 'ink-muted'; n.textContent = 'Inget ändras förrän du sparar regeln.'; out.appendChild(n);
      })
      .catch(function () { out.textContent = 'Kunde inte testa.'; });
  });
});
// Enkel regelrad: utan JS finns en tom extra villkorsrad; med JS ersätts den av «+ villkor».
document.querySelectorAll('[data-rg-simple]').forEach(function (f) {
  var box = f.querySelector('.rg-conds'), add = f.querySelector('[data-rg-addcond]');
  var extra = f.querySelector('[data-rg-extra]');
  if (!box || !add || !extra) { return; }
  var tpl = extra.cloneNode(true);
  extra.parentNode.removeChild(extra);
  add.hidden = false;
  add.addEventListener('click', function () {
    var row = tpl.cloneNode(true); row.removeAttribute('data-rg-extra');
    box.appendChild(row);
    var v = row.querySelector('input[name="c_value[]"]'); if (v) { v.focus(); }
  });
});
</script>
<details class="rg-adv" id="avancerat"<?= $advOpen ? ' open' : '' ?>>
<summary>Avancerat</summary>
<p class="ink-muted rg-lead"><?= e(flow_copy('Grok', 'Automatiken')) ?> läser hela mejlet och sätter produkt, säljare och avsikt. En regel får bara säga om leadet är eget eller köpt. Säkerhet under <?= (int) $reviewMin ?> % hamnar i «Behöver granskas» utan produkt.</p>
<nav class="tabs rg-jump" data-rg-tabs aria-label="Avsnitt"></nav>
<?php
$set = flow_inkorg_settings();
$tagsAll = flow_inkorg_tags();
$changed = function (string $file): string {
    $path = flow_inkorg_dir() . '/' . $file;
    return is_file($path) ? ' · senast ändrad ' . date('Y-m-d', (int) filemtime($path)) : '';
};
$sectionChanged = function (string $section): string {
    return function_exists('flow_inkorg_section_saved_label') ? flow_inkorg_section_saved_label($section) : '';
};
flow_inkorg_section_open('instruktion', flow_copy('Grok-instruktion', 'Automatikens instruktion'), 'Instruktion och produktetiketter' . $sectionChanged('instruktion'), ['tag' => 'form', 'action' => $post, 'class' => 'regel-form is-wide']);
?>
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="inkorg.settings_save">
        <div class="ink-plate">
        <div class="rg-split full">
        <div class="rg-split-main">
        <label class="full">Instruktion<textarea name="intent" rows="12" data-clamp><?= e((string) $set['intent']) ?></textarea></label>
        </div>
        <aside class="rg-help"><?= e(flow_copy('Grok', 'Automatiken')) ?> läser hela mejlet och sätter produkt, säljare och avsikt. En regel får bara säga om leadet är eget eller köpt. Osäkert hamnar i «Behöver granskas» utan produkt.</aside>
        </div>
        <?php if ($regelProdukter): ?><h3 class="full">Produkt → etikett</h3>
<?php endif; ?>
        <?php foreach ($regelProdukter as $pk => $pl):
            $savedTag = (string) ($set['product_tags'][$pk] ?? '');
            $tagKnown = $savedTag !== '' && array_key_exists($savedTag, $tagsAll);
        ?>
        <div class="full">Etikett när produkten är <?= e($pl) ?>
            <div class="chips" role="radiogroup" aria-label="Etikett när produkten är <?= e($pl) ?>">
                <label class="chip-opt"><input type="radio" name="product_tags[<?= e($pk) ?>]" value=""<?= $tagKnown ? '' : ' checked' ?>><span>(ingen)</span></label>
                <?php foreach ($tagsAll as $tid => $tg): ?>
                <label class="chip-opt"><input type="radio" name="product_tags[<?= e($pk) ?>]" value="<?= e((string) $tid) ?>"<?= $tagKnown && $savedTag === (string) $tid ? ' checked' : '' ?>><span><?= e((string) $tg['name']) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
<?php flow_inkorg_section_close('Spara instruktion'); ?>

<?php if (function_exists('flow_inkorg_spam_precheck_lines')): ?>
<div class="ink-plate rg-spam-precheck">
<h2 class="rg-h"><?= e(flow_copy('Spamkontroll före Grok', 'Skräpkontroll före automatiken')) ?></h2>
<ul class="ink-muted">
<?php foreach (flow_inkorg_spam_precheck_lines() as $spamLine): ?>
    <li><?= e($spamLine) ?></li>
<?php endforeach; ?>
</ul>
</div>
<?php endif; ?>
<?php // Engelsk-regeln har Flows bolag (Huvudkontor, Filial) och produkter. Andra kunder ser den inte (kunder_flow_inkorg_neutral). ?>
<?php if (function_exists('flow_inkorg_spam_english_settings') && function_exists('flow_ext_slug') && flow_ext_slug() === 'flow'): $en = flow_inkorg_spam_english_settings(); ?>
<form method="post" action="<?= $post ?>" class="ink-plate regel-form rg-spam-english" id="spam_english">
<?= flow_csrf_field() ?>
<input type="hidden" name="action" value="inkorg.spam_english_save">
<h2 class="rg-h"><?= e(flow_copy('Engelska före Grok', 'Engelska mejl före automatiken')) ?><?= e($sectionChanged('spam_english')) ?></h2>
<p class="full ink-muted">Ett engelskt mejl utan svensk ort, adress eller telefon blir Skräp, och <?= e(flow_copy('Grok', 'automatiken')) ?> anropas inte. Veto (köpt lead, egen avsändare, order, svensk fråga om sol, batteri eller Elbilsladdare) gäller först. Tom lista betyder kodens standard.</p>
<label class="chip-opt"><input type="checkbox" name="english_hq" value="1"<?= !empty($en['enabled']['hq']) ? ' checked' : '' ?>><span>På för Huvudkontor</span></label>
<label class="chip-opt"><input type="checkbox" name="english_branch" value="1"<?= !empty($en['enabled']['branch']) ? ' checked' : '' ?>><span>På för Filial</span></label>
<label class="full">Engelska funktionsord (komma eller ny rad)<textarea name="english_function_words" rows="3"><?= e(!empty($en['custom']['function_words']) ? implode(', ', $en['signals']['function_words']) : '') ?></textarea></label>
<label class="full">Svenska orter<textarea name="english_places" rows="3"><?= e(!empty($en['custom']['places']) ? implode(', ', $en['signals']['places']) : '') ?></textarea></label>
<label class="full">Adressord (gatan, vägen, gränd …)<textarea name="english_address_words" rows="2"><?= e(!empty($en['custom']['address_words']) ? implode(', ', $en['signals']['address_words']) : '') ?></textarea></label>
<p class="full ink-muted">Standard: <?= e(implode(', ', flow_inkorg_spam_english_defaults()['function_words'])) ?>. Postnummer (123 45) och telefon räknas alltid som svenska.</p>
<div class="rg-sec-foot"><button class="rg-save" type="submit">Spara engelsk-regeln</button></div>
</form>
<?php endif; ?>
<div class="rg-grid">
<?php
flow_auto_intent_migrate();
if (function_exists('flow_inkorg_service_intent_migrate')) {
    flow_inkorg_service_intent_migrate();
}
if (function_exists('flow_webshop_intent_migrate')) {
    flow_webshop_intent_migrate();
}
$au = flow_auto_settings();
$auLabels = flow_ext_template('inkorg_quote_labels');
$auLabels = is_array($auLabels) ? $auLabels : [];
$tplN = count(array_filter($au['templates'], fn($t) => trim((string) $t) !== ''));
flow_inkorg_section_open('automatik', 'Automatik', ($au['quote_enabled'] ? 'Offerter på' : 'Offerter av') . ' · ' . $tplN . ' mallar' . $sectionChanged('automatik'), ['tag' => 'form', 'action' => $post, 'class' => 'regel-form']);
?>
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="inkorg.auto_save">
        <h2 class="rg-sr">Automatik efter klassning</h2>
        <?php if ($regelEgna): ?><p class="full ink-muted"><?= e(flow_copy('Grok', 'Automatiken')) ?> avgör utifrån instruktionen ovan. Köpintresse (Elbilsladdare, batteri till befintliga solceller, solceller med batteri): <?= e(flow_gp_auto_sender_phrase()) ?> med mallen nedan och PDF, bara vid första kontakten. Har kunden en specifik fråga i fritexten läggs 1–2 meningar på svenska, utan löften, ovanför mallen. Går svaret inte att skriva hålls offerten. Inget offertutkast. Sedan en påminnelse med länken «mail» till ärendet, och ärendet stängs. Har kunden redan en offert eller en påminnelse skickas ingen ny offert. Ett svar med köp, fråga eller kontaktbegäran får kvittensen nedan från påminnelsens ägare, och ärendet lämnas öppet. Hålls offerten lämnas ärendet öppet i Väntar på offert, med anteckning och påminnelse till produktägaren. Support om en produkt får bara etikett. Nyhetsbrev och reklam utan produkt hamnar i Papperskorgen. Ett lead med produkt flyttas inte dit av automatiken. Leverantörsinformation blir Information.</p>
<?php else: ?><p class="full ink-muted"><?= e(flow_copy('Grok', 'Automatiken')) ?> avgör utifrån instruktionen ovan. Vid köpintresse skickas offerten med mallen nedan, bara vid första kontakten. Har kunden redan en offert eller en påminnelse skickas ingen ny offert. Går svaret inte att skriva hålls offerten och ärendet lämnas öppet med anteckning.</p>
<?php endif; ?>
        <ul class="ink-muted">
        <?php foreach (flow_auto_rule_lines() as $ruleLine): ?>
            <li><?= e($ruleLine) ?></li>
        <?php endforeach; ?>
        </ul>
        <div class="ink-plate">
        <label class="full"><input type="checkbox" name="grok_decides" value="1"<?= !empty($au['grok_decides']) ? ' checked' : '' ?>> <?= e(flow_copy('Grok', 'Automatiken')) ?> bestämmer produkt, avsikt och säljare</label>
        <label class="full"><input type="checkbox" name="auto_quote_enabled" value="1"<?= $au['quote_enabled'] ? ' checked' : '' ?>> Skicka offerter automatiskt</label>
        <label class="full"><input type="checkbox" name="follow_receipt_enabled" value="1"<?= !empty($au['follow_receipt_enabled']) ? ' checked' : '' ?>> Skicka kvittens när kunden svarar</label>
        <label class="full">Kvittens när kunden svarar<textarea name="follow_receipt" rows="3" data-clamp><?= e(flow_follow_receipt_text()) ?></textarea></label>
        <label class="full"><input type="checkbox" name="unknown_product_ask_enabled" value="1"<?= !empty($au['unknown_product_ask']) ? ' checked' : '' ?>> Skicka frågan om okänd produkt</label>
        <label class="full"><input type="checkbox" name="auto_trash_spam" value="1"<?= $au['trash_spam'] ? ' checked' : '' ?>> Nyhetsbrev, reklam och skräp direkt till Papperskorgen</label>
        <?php if (isset($regelProdukter['solceller'])): ?><label class="full"><input type="checkbox" name="sol_calendar_mail_off" value="1"<?= !empty($au['sol_calendar_mail_off']) ? ' checked' : '' ?>> Solceller: stäng av kalendermejl till kund</label>
<?php endif; ?>
        <label class="full">Bara dessa avsändare får offert (test, tomt = alla)<input type="text" name="auto_quote_only_from" value="<?= e(implode(', ', $au['only_from'])) ?>"></label>
        <label class="full">Leadsäljare, en domän per rad<textarea name="lead_sellers" rows="8"><?= e(implode("\n", array_map(static fn(array $row): string => (string) ($row['domain'] ?? ''), (array) ($au['lead_sellers'] ?? [])))) ?></textarea></label>
        <p class="full ink-muted" style="margin:0">Stödlista. När brytaren ovan är på fyller <?= e(flow_copy('Grok', 'automatiken')) ?> på en domän när is_lead_seller har säkerhet minst 0,8. Av är den som tidigare. Privatpost och operatörer hoppas över. En säljardomän blir aldrig kundens e-post eller mottagare. Adressen tas ur mejltexten.</p>
        <?php foreach ((array) ($au['lead_sellers'] ?? []) as $sellerRow): if (!is_array($sellerRow) || (string) ($sellerRow['added'] ?? '') === '') { continue; } ?>
        <p class="full ink-muted" style="margin:0"><?= e((string) $sellerRow['domain']) ?> tillagd <?= e((string) $sellerRow['added']) ?></p>
        <?php endforeach; ?>
        <label>Lägsta säkerhet från <?= e(flow_copy('Grok', 'automatiken')) ?> (%)<input type="number" name="auto_min_confidence" min="50" max="100" value="<?= (int) $au['min_confidence'] ?>"></label>
        <label>Automatiska offerter per timme<input type="number" name="auto_send_per_hour" min="1" max="500" value="<?= (int) $au['per_hour'] ?>"></label>
        <label>Automatiska offerter per dygn<input type="number" name="auto_send_per_day" min="1" max="2000" value="<?= (int) $au['per_day'] ?>"></label>
        <?php foreach ($auLabels as $k => $lab): ?>
        <label class="full">Offertmall <?= e($lab) ?><?php $regelDormant = (string) flow_ext_template('inkorg_dormant_company'); ?><?= $regelDormant !== '' && str_ends_with($k, '_' . $regelDormant) && !flow_inkorg_company_live($regelDormant) ? ' <strong>(vilande: ' . e((string) (((array) flow_ext_template('inkorg_company_labels'))[$regelDormant] ?? $regelDormant)) . ' i Help Scout)</strong>' : '' ?> <span class="ink-muted">(PDF: <?= (function_exists('flow_notiser_quote_pdf_bytes') && is_string(flow_notiser_quote_pdf_bytes($k))) || is_file(flow_auto_quote_pdf_file($k)) ? 'finns' : 'saknas' ?>; tom mall = ingen automatisk offert)</span><textarea name="tpl[<?= e($k) ?>]" rows="6" data-clamp><?= e((string) ($au['templates'][$k] ?? '')) ?></textarea></label>
        <?php endforeach; ?>
        </div>
<?php flow_inkorg_section_close('Spara automatik'); ?>

<?php
$rb = flow_rebook_settings();
$rbLog = flow_rebook_done();
flow_inkorg_section_open('ombokning', 'Ombokning', ($rb['enabled'] ? 'På' : 'Av') . $sectionChanged('ombokning'), ['tag' => 'form', 'action' => $post, 'class' => 'regel-form']);
?>
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="inkorg.rebook_save">
        <p class="ink-muted">När en kund med en kommande bokning skriver att tiden inte passar läser <?= e(flow_copy('Grok', 'automatiken')) ?> mejlet med instruktionen nedan. Med «Bara avsändarens e-post» (på tills den bockas av) agerar ombokningen bara när From är bokningens e-post. Träff på telefon eller bara gatuadress flyttar inget och svarar inte: ärendet lämnas till personalen med anteckning och tilldelning. Är rutan av agerar ombokningen även när telefonnumret i mejlet är bokningens, men en träff som bara är gatuadress lämnas fortfarande till personalen. Föreslår kunden en tid som är ledig enligt bokningsreglerna (<?= $regelEgna ? 'vardag 07–17, hel/halvtimme, batteri från 4:e arbetsdagen, Elbilsladdare 2 dagar, sol 14 dagar, Filial sol mån–tis eller tor–fre, samma personal och längd' : 'samma personal och längd' ?>) flyttas bokningen och bekräftelsen går till bokningens e-post, sedan stängs ärendet. Annars föreslås 2–3 lediga tider, eller kunden ombeds föreslå två egna, och nästa svar prövas igen. Allt syns som anteckning i ärendet och i orderns aktivitet. Osäkert, stängd order eller passerad bokning lämnas öppet till er.</p>
        <div class="ink-plate">
        <label class="full"><input type="checkbox" name="rebook_enabled" value="1"<?= $rb['enabled'] ? ' checked' : '' ?>> Påslagen</label>
        <label class="full"><input type="checkbox" name="rebook_email_only" value="1"<?= !empty($rb['email_only']) ? ' checked' : '' ?>> Bara avsändarens e-post (telefon och adress lämnas till personal)</label>
        <label class="full">Bara dessa avsändare (test, tomt = alla kunder)<input type="text" name="rebook_only_from" value="<?= e(implode(', ', $rb['only_from'])) ?>"></label>
        <label>Lägsta säkerhet från <?= e(flow_copy('Grok', 'automatiken')) ?> (%)<input type="number" name="rebook_min_confidence" min="50" max="100" value="<?= (int) $rb['min_confidence'] ?>"></label>
        <label class="full">Instruktion till <?= e(flow_copy('Grok', 'automatiken')) ?><textarea name="rebook_prompt" rows="8" data-clamp><?= e($rb['prompt']) ?></textarea></label>
        <?php if ($rbLog): ?>
        <div class="full ink-muted"><strong>Senaste prövningar</strong><ul>
        <?php foreach (array_slice(array_reverse($rbLog, true), 0, 10, true) as $rbMid => $rbRow): ?>
            <li><?= e(substr((string) ($rbRow['at'] ?? ''), 0, 16)) ?> · <?= e((string) ($rbRow['action'] ?? '')) ?><?= !empty($rbRow['why']) ? ' · ' . e((string) $rbRow['why']) : '' ?><?= !empty($rbRow['to']) ? ' · ny tid ' . e((string) $rbRow['to']) : '' ?> · <a href="<?= e(flow_url('index.php?p=inkorg&id=' . rawurlencode((string) ($rbRow['thread'] ?? '')))) ?>">ärendet</a></li>
        <?php endforeach; ?>
        </ul></div>
        <?php endif; ?>
        </div>
<?php flow_inkorg_section_close('Spara ombokning'); ?>
</div>

<?php flow_inkorg_section_open('exempel', 'Flaggexempel', count($set['examples']) . ' exempel' . $sectionChanged('exempel')); ?>
<p class="ink-muted">Skräp/Inte skräp-knapparna och varje gång någon ändrar typ eller etiketter i ett ärende sparas här, så att <?= e(flow_copy('Grok', 'automatiken')) ?> blir bättre. Ta bort ett exempel om det styr fel. De 20 mest relevanta (samma avsändardomän först, sedan de senaste) skickas med till <?= e(flow_copy('Grok', 'automatiken')) ?>.</p>
<?php if (!$set['examples']): ?><p class="ink-muted">Inga exempel än.</p><?php else: ?>
<ol class="regel-list rg-board">
    <?php foreach (array_reverse($set['examples']) as $ex): ?>
    <li class="rc"><div class="regel-main"><strong class="<?= $ex['label'] === 'skrap' ? 'rg-bad' : 'rg-good' ?>"><?= e(flow_inkorg_example_label_text((string) $ex['label'])) ?></strong><?= !empty($ex['by']) ? ' · ' . e((string) $ex['by']) : '' ?> · <?= e((string) $ex['from']) ?> · <?= e((string) $ex['subject']) ?><div class="ink-muted"><?= e((string) $ex['snippet']) ?></div></div>
    <div class="regel-actions"><form method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort exemplet?')"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.example_delete"><input type="hidden" name="id" value="<?= e((string) $ex['id']) ?>"><button class="rg-del" type="submit">Ta bort</button></form></div></li>
    <?php endforeach; ?>
</ol>
<?php endif; ?>
<?php flow_inkorg_section_close(); ?>

<?php
$senderSeed = flow_inkorg_is_admin() ? flow_inkorg_sender_rules_seed() : [];
if (array_filter($senderSeed)):
    $senderPlan = flow_inkorg_sender_rules_import(true);
    $senderNames = ['lead' => 'Lead-källa', 'information' => 'Information', 'spam' => 'Spam'];
    flow_inkorg_section_open('avsandarregler', 'Avsändarregler att lägga in', count($senderPlan['add']) . ' nya, ' . count($senderPlan['skip']) . ' finns redan');
?>
<p class="ink-muted">Domäner (med underdomäner) och adresser som blir vanliga regler överst i listan. Lead-källa och Information låter <?= e(flow_copy('Grok', 'automatiken')) ?> förfina kategorin; Spam blir Skräp utan <?= e(flow_copy('Grok', 'automatiken')) ?>. Inget befintligt ändras eller tas bort.</p>
<ul class="regel-hits">
<?php foreach (['add' => 'ny', 'skip' => 'finns redan'] as $planKey => $planLabel): foreach ($senderPlan[$planKey] as $row): ?>
    <li><?= e($senderNames[$row['kind']] ?? $row['kind']) ?> · <?= e($row['entry']) ?> · <span class="ink-label"><?= e($planLabel) ?></span></li>
<?php endforeach; endforeach; ?>
</ul>
<?php if ($senderPlan['add']): ?>
<form method="post" action="<?= $post ?>" onsubmit="return confirm('Lägga in <?= count($senderPlan['add']) ?> regler överst i listan?')"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.sender_rules_import"><input type="hidden" name="dry" value="0"><button class="rg-save" type="submit">Lägg in <?= count($senderPlan['add']) ?> regler</button></form>
<?php endif; ?>
<?php flow_inkorg_section_close(); endif; ?>
<?php flow_inkorg_section_open('regler-avancerat', 'Avancerade regler', $advCount . ' av ' . count($rules) . ' regler är avancerade' . $changed('rules.json'), ['force' => $prefillAdv !== null]); ?>
<p class="ink-muted">Full redigerare för regler med regex, listor, mejlhuvud, etiketter, tilldelning eller «fortsätt till nästa regel». Redigera en avancerad regel med knappen i listan ovanför. Testa mot befintliga mejl gör du med «Testa mot mejl» på regelraden eller «Testa regel» här.</p>
<?php if ($prefillAdv === null): ?>
<a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&ny=1&adv=1')) ?>#regler-avancerat">+ Ny avancerad regel</a>
<?php else: ?>
<form class="regel-form" method="post" action="<?= $post ?>">
    <div class="ink-plate">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="inkorg.rule_save">
        <input type="hidden" name="id" value="<?= e((string) ($prefillAdv['id'] ?? '')) ?>">
        <label class="full">Namn<input name="name" value="<?= e((string) ($prefillAdv['name'] ?? '')) ?>" maxlength="80"></label>
        <label class="full">Villkoren
            <select name="match"><option value="all"<?= ($prefillAdv['match'] ?? 'all') === 'all' ? ' selected' : '' ?>>Alla ska stämma (OCH)</option><option value="any"<?= ($prefillAdv['match'] ?? '') === 'any' ? ' selected' : '' ?>>Något ska stämma (ELLER)</option></select>
        </label>
        <?php foreach ($prefillAdv['conditions'] as $c): ?>
        <div class="full regel-cond">
            <select name="c_field[]" aria-label="Villkor"><option value="">(inget villkor)</option><?php foreach ($fields as $k => $v): ?><option value="<?= e($k) ?>"<?= ($c['field'] ?? '') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
            <input name="c_header[]" value="<?= e((string) ($c['header'] ?? '')) ?>" placeholder="Mejlhuvud, t.ex. List-Unsubscribe" aria-label="Mejlhuvud">
            <select name="c_op[]" aria-label="Jämförelse"><?php foreach ($ops as $k => $v): ?><option value="<?= e($k) ?>"<?= ($c['op'] ?? '') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
            <textarea name="c_value[]" rows="2" aria-label="Värde" placeholder="Värde, regex (/…/i) eller list-id (t.ex. hoj-prio)"><?= e((string) ($c['value'] ?? '')) ?></textarea>
        </div>
        <?php endforeach; ?>
        <label>Typ
            <select name="type"><option value=""<?= ($prefillAdv['type'] ?? '') === '' && !empty($prefillAdv['continue']) ? ' selected' : '' ?>>(bara etikett)</option><?php foreach (flow_inkorg_types() as $g => $ts): if ($g === 'Oklassad') continue; ?><optgroup label="<?= e($g) ?>"><?php foreach ($ts as $t): ?><option<?= ($prefillAdv['type'] ?? '') === $t && empty($prefillAdv['refine']) ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?><optgroup label="<?= e(flow_copy('Grok förfinar', 'Automatiken förfinar')) ?>"><option value="refine:lead"<?= ($prefillAdv['refine'] ?? '') === 'lead' ? ' selected' : '' ?>>Lead-källa (<?= e(flow_copy('Grok', 'automatiken')) ?> väljer produkt)</option><option value="refine:information"<?= ($prefillAdv['refine'] ?? '') === 'information' ? ' selected' : '' ?>>Information (<?= e(flow_copy('Grok', 'automatiken')) ?> avgör om svar behövs)</option></optgroup></select>
        </label>
        <label>Säkerhet (under <?= (int) $reviewMin ?> = till granskning)<input name="confidence" type="number" min="0" max="100" value="<?= (int) ($prefillAdv['confidence'] ?? 100) ?>"></label>
        <div class="full ink-row"><span class="ink-muted">Lägg till etikett:</span><?php foreach (flow_inkorg_tags() as $tid => $tg): ?><label class="regel-check"><span><input type="checkbox" name="add_tags[]" value="<?= e((string) $tid) ?>"<?= in_array($tid, (array) ($prefillAdv['add_tags'] ?? []), true) ? ' checked' : '' ?>> <?= e($tg['name']) ?></span></label><?php endforeach; ?></div>
        <label>Tilldela<select name="assign"><option value="">(ingen)</option><?php foreach (flow_inkorg_staff() as $pid => $pn): ?><option value="<?= e((string) $pid) ?>"<?= ($prefillAdv['assign'] ?? '') === $pid ? ' selected' : '' ?>><?= e($pn) ?></option><?php endforeach; ?></select></label>
        <label class="regel-check"><span><input type="checkbox" name="continue" value="1"<?= !empty($prefillAdv['continue']) ? ' checked' : '' ?>> Fortsätt till nästa regel</span></label>
        <div class="full ink-row">
            <button class="rg-save" type="submit">Spara regel</button>
            <button class="rg-ghost" type="button" data-rule-test>Testa regel</button>
            <a class="rg-ghost" href="<?= $post ?>#regler-avancerat">Avbryt</a>
        </div>
        <div class="full" data-rule-result aria-live="polite"></div>
    </div>
</form>
<script>
(function () {
  var b = document.querySelector('[data-rule-test]');
  if (!b) { return; }
  b.addEventListener('click', function () {
    var f = b.form, out = f.querySelector('[data-rule-result]'), fd = new FormData(f);
    fd.set('action', 'inkorg.rule_test');
    out.textContent = 'Testar mot befintliga mejl…';
    var url = f.getAttribute('action') || '';
    fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        var row = j.row || {};
        if (j.ok === false || row.count === undefined) { out.textContent = j.error || j.message || 'Kunde inte testa.'; return; }
        out.innerHTML = '';
        var h = document.createElement('p'); h.className = 'ink-muted';
        h.textContent = 'Träffar ' + row.count + ' av ' + row.total + ' mejl. Inget har ändrats.' + (row.count > row.hits.length ? ' Visar de ' + row.hits.length + ' senaste.' : '');
        out.appendChild(h);
        var ul = document.createElement('ul'); ul.className = 'regel-hits';
        row.hits.forEach(function (x) {
          var li = document.createElement('li'), a = document.createElement('a');
          a.href = 'index.php?p=inkorg&id=' + encodeURIComponent(x.thread);
          a.textContent = (x.subject || '(ingen rubrik)') + ' · ' + x.from + ' · nu: ' + x.type;
          li.appendChild(a); ul.appendChild(li);
        });
        out.appendChild(ul);
      })
      .catch(function () { out.textContent = 'Kunde inte testa.'; });
  });
})();
</script>
<?php endif; ?>

<?php flow_inkorg_section_close(); ?>
<?php flow_inkorg_section_open('listor', 'Listor', count($lists) . ' listor' . $changed('rules.json'), ['force' => (string) ($_GET['lista'] ?? '') !== '']); ?>
<p class="ink-muted">Ord och orter som reglerna använder. Ett ord per rad; en rad som börjar med / är en regex.</p>
<?php $editList = (string) ($_GET['lista'] ?? ''); ?>
<ul class="regel-list rg-board">
    <?php foreach ($lists + ($editList === 'ny' ? ['' => ['name' => '', 'entries' => []]] : []) as $lid => $list): ?>
    <li class="regel">
        <?php if ($editList === (string) $lid || ($editList === 'ny' && $lid === '')): ?>
        <form class="regel-form full" method="post" action="<?= $post ?>" style="flex:1">
            <div class="ink-plate">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="inkorg.list_save">
                <label>Id<input name="list_id" value="<?= e((string) $lid) ?>"<?= $lid !== '' ? ' readonly' : '' ?>></label>
                <label>Namn<input name="list_name" value="<?= e((string) ($list['name'] ?? '')) ?>"></label>
                <label class="full">Ord (ett per rad)<textarea name="entries" rows="10" data-clamp><?= e(implode("\n", (array) ($list['entries'] ?? []))) ?></textarea></label>
                <div class="full ink-row"><button class="rg-save" type="submit">Spara lista</button><a class="rg-ghost" href="<?= $post ?>#listor">Avbryt</a></div>
            </div>
        </form>
        <?php else: ?>
        <span class="regel-main">
            <span class="regel-name"><?= e((string) ($list['name'] ?? $lid)) ?></span>
            <span class="regel-desc"><?= e((string) $lid) ?> · <?= count((array) ($list['entries'] ?? [])) ?> rader: <?= e(mb_substr(implode(', ', (array) ($list['entries'] ?? [])), 0, 120)) ?>…</span>
        </span>
        <span class="regel-actions">
            <a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&lista=' . rawurlencode((string) $lid) . '#listor')) ?>">Ändra</a>
            <form method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort listan?')"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.list_delete"><input type="hidden" name="list_id" value="<?= e((string) $lid) ?>"><button class="rg-del" type="submit">Ta bort</button></form>
        </span>
        <?php endif; ?>
    </li>
    <?php endforeach; ?>
</ul>
<a class="rg-ghost" href="<?= e(flow_url('index.php?p=inkorg-regler&lista=ny#listor')) ?>">Ny lista</a>
<?php flow_inkorg_section_close(); ?>
</details>
<script>
(function () {
  var d = document.getElementById('avancerat');
  if (!d) { return; }
  function show() {
    var id = (location.hash || '').replace('#', '');
    var el = id ? document.getElementById(id) : null;
    if (el && d.contains(el)) { d.open = true; }
  }
  show();
  window.addEventListener('hashchange', show);
})();
</script>
<?php flow_inkorg_section_script(); ?>
</div>
</div>
<?php
return ob_get_clean();
