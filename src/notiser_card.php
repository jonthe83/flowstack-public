<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @var array $row */
/** @var array $filter */
/** @var callable $keep */
/** @var callable $notisMatch */
/** @var string $postTo */
/** @var bool $useFilter */

$status = (string) ($row['status'] ?? '');
$statusClass = $status === 'Aktiv' ? 'is-aktiv' : ($status === 'Problem' ? 'is-problem' : 'is-av');
$channel = (string) ($row['channel'] ?? '');
$enabled = !array_key_exists('enabled', $row) || !empty($row['enabled']);
$show = !$useFilter || $notisMatch($row);

ob_start();
?>
<li class="notis-card <?= e($statusClass) ?><?= $enabled ? '' : ' is-off' ?>" data-ch="<?= e($channel) ?>" data-st="<?= e($status) ?>" data-q="<?= e(flow_notiser_haystack($row)) ?>"<?= $show ? '' : ' hidden' ?>>
    <form class="notis-switch" method="post" action="<?= e($postTo) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="notiser.toggle">
        <input type="hidden" name="id" value="<?= e((string) ($row['id'] ?? '')) ?>">
        <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
        <?= $keep($filter) ?>
        <button class="btn notis-toggle<?= $enabled ? ' is-on' : '' ?>" type="submit" aria-pressed="<?= $enabled ? 'true' : 'false' ?>" title="<?= e($enabled ? flow_copy('Läge: På. Klicka för att stänga av.', 'På – klicka för att stänga av') : flow_copy('Läge: Av. Klicka för att sätta på.', 'Av – klicka för att sätta på')) ?>" aria-label="<?= e($enabled ? flow_copy('Läge på. Stäng av ', 'Stäng av ') . (string) ($row['name'] ?? 'notisen') : flow_copy('Läge av. Sätt på ', 'Sätt på ') . (string) ($row['name'] ?? 'notisen')) ?>"><?= $enabled ? 'På' : 'Av' ?></button>
    </form>
    <details class="notis-fold">
        <?php
        // Påminnelsernas och offertmallarnas kompakta rad (förslag A).
        $dotKey = ['sol' => 'is-sol', 'batteri' => 'is-batteri', 'laddbox' => 'is-elbil', 'service' => 'is-service'][(string) ($row['product'] ?? '')] ?? 'is-none';
        $rowTags = flow_notiser_row_tags($row);
        ?>
        <summary class="notis-row">
            <span class="notis-dot <?= e($dotKey) ?>" aria-hidden="true"></span>
            <span class="notis-name"><?= e((string) ($row['name'] ?? '')) ?></span>
            <span class="notis-meta">
                <span class="notis-kan">
                    <?php if ($channel === 'sms'): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v11H8l-4 3z"/></svg>SMS
                    <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5.5" width="17" height="13" rx="2.2"/><path d="M4 7.2l8 6 8-6"/></svg>Mejl
                    <?php endif; ?>
                </span>
                <span class="notis-tags">
                    <?php foreach ($rowTags as $tag): ?><span class="notis-tag"><?= e($tag) ?></span><?php endforeach; ?>
                </span>
                <span class="notis-status <?= e($statusClass) ?>"><?= e($status) ?></span>
                <span class="notis-when">
                    <span class="notis-used">Senast <?= (string) ($row['last_used'] ?? '') !== '' ? e((string) $row['last_used']) : 'aldrig' ?></span>
                    <?php if ((string) ($row['last_test'] ?? '') !== ''): ?>
                        <span class="notis-used">Test <?= e((string) $row['last_test']) ?></span>
                    <?php endif; ?>
                </span>
            </span>
            <?php if ($status === 'Problem' && (string) ($row['problem'] ?? '') !== ''): ?>
                <span class="notis-why"><?= e((string) $row['problem']) ?></span>
            <?php endif; ?>
        </summary>
        <div class="notis-more">
            <?php if ((string) ($row['problem'] ?? '') !== ''): ?>
                <p class="notis-problem"><?= e((string) $row['problem']) ?></p>
            <?php endif; ?>
            <p class="notis-sender"><span>Avsändare</span> <?= (string) ($row['sender'] ?? '') !== '' ? e((string) $row['sender']) : 'saknas' ?></p>
            <p class="notis-trigger"><?= e((string) ($row['trigger'] ?? '')) ?></p>
            <p class="notis-source"><?= e((string) ($row['edit'] ?? '')) ?><?php if ((string) ($row['source'] ?? '') !== ''): ?> · <?= e((string) $row['source']) ?><?php endif; ?> · Senaste 30 dagarna <?= (int) ($row['sends_30d'] ?? 0) ?></p>
            <?php if ((array) ($row['attachments'] ?? []) !== []): ?>
                <p class="notis-body-label">Bilagor</p>
                <ul class="notis-files">
                    <?php foreach ((array) $row['attachments'] as $att): ?>
                        <?php if (!is_array($att)) { continue; } ?>
                        <li>
                            <?php if ((string) ($att['href'] ?? '') !== '' && empty($att['missing'])): ?>
                                <a href="<?= e((string) $att['href']) ?>"><?= e((string) ($att['name'] ?? 'bilaga')) ?></a>
                            <?php else: ?>
                                <span><?= e((string) ($att['name'] ?? 'bilaga')) ?></span>
                            <?php endif; ?>
                            <small><?= !empty($att['missing']) ? 'saknas' : e(flow_notiser_bytes_label((int) ($att['bytes'] ?? 0))) ?><?php if ((string) ($att['sha256'] ?? '') !== ''): ?> · <?= e((string) $att['sha256']) ?><?php endif; ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($row['updated_by'])): ?>
                <p class="notis-audit">Text ändrad av <?= e((string) $row['updated_by']) ?><?php if ((string) ($row['updated_at'] ?? '') !== ''): ?> · <?= e((string) $row['updated_at']) ?><?php endif; ?></p>
            <?php endif; ?>
            <?php if (!empty($row['pdf_updated_by'])): ?>
                <p class="notis-audit">PDF ändrad av <?= e((string) $row['pdf_updated_by']) ?><?php if ((string) ($row['pdf_updated_at'] ?? '') !== ''): ?> · <?= e((string) $row['pdf_updated_at']) ?><?php endif; ?></p>
            <?php endif; ?>
            <?php if ((string) ($row['preview_html'] ?? '') !== ''): ?>
                <p class="notis-body-label">Förhandsvisning</p>
                <p class="notis-audit"><?= e(flow_copy('Exempelperson Anna Exempel. Förnamn är Anna.', 'Exempel: Anna Exempel. Så här ser brevet ut för Anna.')) ?> Kontaktuppgifterna under brevet är hennes och läggs till sist i ett riktigt utskick.<?php if (str_contains((string) ($row['preview_html'] ?? ''), 'data:image')): ?> Bilderna är samma filer som utskicket bifogar.<?php endif; ?></p>
                <?php if ((string) ($row['preview_subject'] ?? '') !== ''): ?>
                    <p class="notis-audit">Ämne i utskicket: <?= e((string) $row['preview_subject']) ?></p>
                <?php endif; ?>
                <div class="mall-forhands"><?= (string) $row['preview_html'] ?></div>
                <?php if ((string) ($row['preview_pdf'] ?? '') !== ''): ?>
                    <p class="notis-audit">PDF i utskicket: <?= e((string) $row['preview_pdf']) ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($row['editable'])): ?>
                <form class="notis-edit" method="post" action="<?= e($postTo) ?>" enctype="multipart/form-data">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="notiser.save">
                    <input type="hidden" name="id" value="<?= e((string) ($row['id'] ?? '')) ?>">
                    <?php if (function_exists('flow_offert_mall_id_fran_notis') && flow_offert_mall_id_fran_notis((string) ($row['id'] ?? '')) !== '' && function_exists('flow_offert_mall_forklaring')): ?>
                        <?= flow_offert_mall_forklaring((string) ($row['company'] ?? ''), (string) ($row['product'] ?? '')) ?>
                    <?php endif; ?>
                    <label>
                        <span>Meddelande</span>
                        <textarea name="body" rows="8"><?= e((string) ($row['body'] ?? '')) ?></textarea>
                    </label>
                    <?php if ((string) ($row['pdf_key'] ?? '') !== ''): ?>
                        <label>
                            <span>PDF, högst 8 MB</span>
                            <input type="file" name="pdf" accept="application/pdf,.pdf">
                        </label>
                    <?php endif; ?>
                    <button class="btn" type="submit">Spara</button>
                    <?= $keep($filter) ?>
                </form>
                <?php if (!empty($row['can_restore'])): ?>
                    <form class="notis-restore" method="post" action="<?= e($postTo) ?>">
                        <?= flow_csrf_field() ?>
                        <input type="hidden" name="action" value="notiser.restore">
                        <input type="hidden" name="id" value="<?= e((string) ($row['id'] ?? '')) ?>">
                        <button class="btn" type="submit">Återställ text</button>
                        <?= $keep($filter) ?>
                    </form>
                <?php endif; ?>
                <?php if (!empty($row['pdf_can_restore'])): ?>
                    <form class="notis-restore" method="post" action="<?= e($postTo) ?>">
                        <?= flow_csrf_field() ?>
                        <input type="hidden" name="action" value="notiser.restore_pdf">
                        <input type="hidden" name="id" value="<?= e((string) ($row['id'] ?? '')) ?>">
                        <button class="btn" type="submit">Återställ PDF</button>
                        <?= $keep($filter) ?>
                    </form>
                <?php endif; ?>
            <?php elseif ((string) ($row['body'] ?? '') !== ''): ?>
                <div class="notis-body">
                    <p class="notis-body-label">Meddelande</p>
                    <pre><?= e((string) $row['body']) ?></pre>
                </div>
            <?php endif; ?>
        </div>
    </details>
</li>
<?php
return ob_get_clean();
