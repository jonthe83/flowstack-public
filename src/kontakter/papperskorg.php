<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
require_once dirname(__DIR__) . '/reminders/trad_papperskorg.php'; // flow_trash_by_text (kund: «av dig»)
flow_deny_if_direct(__FILE__);

/**
 * Vyn «Raderade» (?p=kontakter&v=raderade): mjukt raderade kontakter med en Återställ-knapp per rad, ingen popup.
 * Personnummer visas aldrig här.
 */
function flow_kontakter_trash_page_html(?string $flash = null, ?string $error = null): string
{
    $rows = flow_kontakter_list_deleted(200);
    ob_start();
    echo flow_error_html($error);
    ?>
<div class="apple-app crm-app">
    <header class="crm-top">
        <div class="crm-top-text">
            <h1 class="crm-title"><?= e(flow_copy('Raderade kontakter', 'Papperskorg')) ?></h1>
            <p class="crm-sub"><?= count($rows) ?> <?= e(flow_copy('st', 'i papperskorgen')) ?> · <a href="<?= e(flow_url('index.php?p=kontakter')) ?>">Tillbaka till <?= e(flow_copy('kontakter', 'Kontakter')) ?></a></p>
<?php if (flow_copy_core()): ?><p class="lead">Här ligger raderade kontakter. Återställ en så kommer den tillbaka.</p><?php endif; ?>
        </div>
    </header>
    <?= flow_flash_html($flash) ?>
    <section class="apple-main crm-main">
        <?php if ($rows === []): ?>
            <?= flow_empty_html() ?>
        <?php endif; ?>
        <ul class="list apple-list">
            <?php foreach ($rows as $item): ?>
                <?php
                $row = $item['row'];
                $name = function_exists('flow_kontakt_list_name') ? flow_kontakt_list_name($row) : '';
                $place = implode(' ', array_filter([trim((string) ($row['postal_code'] ?? '')), trim((string) ($row['city'] ?? ''))], static fn (string $v): bool => $v !== ''));
                $address = implode(' · ', array_filter([trim((string) ($row['street'] ?? '')), $place], static fn (string $v): bool => $v !== ''));
                $trashBy = flow_copy_core() ? flow_trash_by_text($item['deleted_by']) : $item['deleted_by'];
                ?>
                <li class="item">
                    <span class="item-main">
                        <strong><?= e($name !== '' ? $name : 'Utan namn') ?></strong>
                        <?php if ($address !== ''): ?><span class="item-sub"><?= e($address) ?></span><?php endif; ?>
                        <span class="item-sub">Raderad <?= e($item['deleted_at']) ?><?php if ($trashBy !== ''): ?> av <?= e($trashBy) ?><?php endif; ?></span>
                    </span>
                    <form method="post" action="<?= e(flow_url('index.php?p=kontakter')) ?>">
                        <?= flow_csrf_field() ?>
                        <input type="hidden" name="action" value="kontakter.restore">
                        <input type="hidden" name="id" value="<?= e($item['id']) ?>">
                        <button type="submit" class="chip">Återställ</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>
    <?php

    return (string) ob_get_clean();
}
