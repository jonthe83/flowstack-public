<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

$GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] = 1;
$GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = 1;

$post = e(flow_url('index.php?p=inkorg-svar'));
$svarEdit = (string) ($_GET['svar'] ?? '');
$items = flow_inkorg_svar_list();
$editRow = $svarEdit === 'ny' ? ['id' => '', 'name' => '', 'text' => ''] : null;
foreach ($items as $it) {
    if ($svarEdit !== '' && $it['id'] === $svarEdit) {
        $editRow = $it;
    }
}

ob_start();
?>
<div class="vyer-page">
<div class="head">
    <div>
        <h1 class="crm-title">Färdiga svar</h1>
    </div>
    <a class="vy-back" href="<?= e(flow_url('index.php?p=inkorg')) ?>">← Inkorg</a>
</div>
<?= flow_flash_html($flash ?? null) ?>

<p class="vy-desc">Färdiga svar visas i svarsrutan i Inkorg under knappen «Färdiga svar». Du väljer ett svar och infogar det i texten. Inget skickas av det här. Du skickar själv, som vanligt.</p>
<p class="vy-desc">Skriv {förnamn}, {namn}, {företag}, {ansvarig} eller {avsändare} där värdet ska fyllas i. {förnamn} och {namn} tas ur kontaktens namn, {ansvarig} är ärendets ansvariga och {avsändare} är du som svarar. Ifyllda värden markeras i förhandsvisningen. Okända variabler står kvar, så att du ser att något saknas.</p>

<h2 id="svar">Svar</h2>
<?php if ($items === []): ?>
<p class="vy-desc">Inga färdiga svar än.</p>
<?php endif; ?>
<ul class="vy-list">
    <?php foreach ($items as $it): ?>
    <li class="vy">
        <span class="vy-main">
            <span class="vy-name"><?= e($it['name']) ?></span>
            <span class="vy-desc"><?= e((string) strtok($it['text'], "\n")) ?></span>
        </span>
        <span class="vy-actions">
            <a class="vy-ghost" href="<?= e(flow_url('index.php?p=inkorg-svar&svar=' . rawurlencode($it['id']))) ?>">Ändra</a>
            <form method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort svaret?')"><?= flow_csrf_field() ?><input type="hidden" name="action" value="inkorg.svar_delete"><input type="hidden" name="id" value="<?= e($it['id']) ?>"><button class="vy-del" type="submit">Ta bort</button></form>
        </span>
    </li>
    <?php endforeach; ?>
</ul>

<?php if ($editRow !== null): ?>
<h2 id="svar-form"><?= $editRow['id'] === '' ? 'Nytt svar' : 'Ändra svar' ?></h2>
<form class="vy-form" method="post" action="<?= $post ?>">
    <div class="plate">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="inkorg.svar_save">
        <input type="hidden" name="id" value="<?= e($editRow['id']) ?>">
        <label class="full">Namn<input type="text" name="name" value="<?= e($editRow['name']) ?>" maxlength="<?= (int) FLOW_INKORG_SVAR_MAX_NAME ?>" required></label>
        <label class="full">Text<textarea name="text" rows="8" maxlength="<?= (int) FLOW_INKORG_SVAR_MAX_TEXT ?>" required><?= e($editRow['text']) ?></textarea></label>
        <button class="vy-save" type="submit">Spara</button>
        <a class="vy-ghost" href="<?= e(flow_url('index.php?p=inkorg-svar')) ?>">Avbryt</a>
    </div>
</form>
<?php else: ?>
<a class="vy-ghost" href="<?= e(flow_url('index.php?p=inkorg-svar&svar=ny')) ?>">Nytt svar</a>
<?php endif; ?>
</div>
<?php
return ob_get_clean();
