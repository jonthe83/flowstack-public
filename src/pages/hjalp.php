<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/hjalp.php';

// Allt i en closure så att sidans variabler inte läcker in i index.php.
return (static function (): string {
    $url = static fn (array $p): string => e(flow_url('index.php?' . http_build_query($p)));
    $esc = static fn ($v): string => e((string) $v);
    $hasMedia = static fn (string $fil): bool => $fil !== '' && is_file(dirname(__DIR__, 2) . '/assets/hjalp/' . basename($fil));
    $media = static fn (string $fil): string => e(flow_asset_url('assets/hjalp/' . $fil));
    $film = static fn (string $fil): string => e(flow_url('index.php?' . http_build_query(['p' => 'hjalp', 'media' => $fil])));
    $supportUrl = static fn (): string => e(flow_url('index.php?' . http_build_query(['p' => 'fel', 'flik' => 'bugg'])));
    $admin = hjalp_admin();
    $vy = 'start';
    $artikel = null;
    $sektion = null;
    // Array-parametrar (?q[]=x) blir tom sträng i stället för «Array to string»-varning.
    $get = static fn (string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
    $q = trim($get('q'));
    $sf = $get('sf');

    if (isset($_GET['a'])) {
        $vy = 'artikel';
        $artikel = hjalp_artikel($get('a'));
    } elseif (isset($_GET['s'])) {
        $vy = 'sektion';
        $sektion = $get('s');
    } elseif ($q !== '') {
        $vy = 'sok';
    } elseif (isset($_GET['fran'])) {
        $mal = hjalp_fran($get('fran'));
        $vy = $mal['typ'];
        $artikel = isset($mal['slug']) ? hjalp_artikel($mal['slug']) : null;
        $sektion = $mal['key'] ?? null;
    }
    if (($vy === 'artikel' && $artikel === null) || ($vy === 'sektion' && ($sektion === null || !hjalp_sektion_finns($sektion)))) {
        $vy = 'saknas';
        http_response_code(404);
    }

    $sokResultat = $vy === 'sok' ? hjalp_sok($q, $sf !== '' && hjalp_sektion_finns($sf) ? $sf : null) : [];

    ob_start();
    ?>
<link rel="stylesheet" href="<?= $esc(flow_asset_url('assets/css/hjalp.css')) ?>">
<div class="hj">
<?php if ($vy === 'start'): ?>
    <div class="hj-hero">
        <h1>Hur kan vi hjälpa dig?</h1>
        <p>Guider och korta videor som visar hur Flowstack används.</p>
        <form class="hj-search" method="get" action="<?= $esc(flow_url('index.php')) ?>" role="search">
            <input type="hidden" name="p" value="hjalp">
            <input type="search" name="q" placeholder="Sök i hjälpen, till exempel «svara på mejl»" aria-label="Sök i hjälpen">
        </form>
        <div class="hj-pop"><span>Vanliga sökningar:</span>
            <?php foreach (['svara på mejl', 'ny kontakt', 'offert', 'boka tid', 'påminnelse'] as $fras): ?>
                <a href="<?= $url(['p' => 'hjalp', 'q' => $fras]) ?>"><?= $esc($fras) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php if ($admin): ?>
        <p class="hj-admin">Du ser även utkast eftersom du är admin. <?= (int) hjalp_utkast_antal() ?> utkast väntar på godkännande.</p>
    <?php endif; ?>

    <div class="hj-sec"><h2>Hjälp per app</h2></div>
    <div class="hj-grid">
        <?php foreach (hjalp_sektioner() as $nyckel => $sek): ?>
            <?php if ($sek['under'] !== null) { continue; } ?>
            <?php
            $arts = hjalp_sektion_artiklar($nyckel);
            $videor = count(array_filter($arts, static fn (array $a): bool => $a['video'] !== null));
            ?>
            <a class="hj-card" href="<?= $url(['p' => 'hjalp', 's' => $nyckel]) ?>">
                <h3><?= $esc($sek['titel']) ?></h3>
                <div class="hj-card-meta">
                    <span><?= $esc(hjalp_plural(count($arts), 'artikel', 'artiklar')) ?></span>
                    <span>▸ <?= $esc(hjalp_plural($videor, 'video', 'videor')) ?></span>
                </div>
                <?php foreach (hjalp_sektioner() as $under => $u): ?>
                    <?php if ($u['under'] === $nyckel): ?>
                        <span class="hj-sub"><?= $esc($u['titel']) ?> · <?= $esc(count(hjalp_sektion_direkt($under))) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="hj-two">
        <div>
            <div class="hj-sec"><h2>Korta videor</h2></div>
            <div class="hj-vids">
                <?php foreach (hjalp_synliga() as $a): ?>
                    <?php if ($a['video'] === null) { continue; } ?>
                    <a class="hj-vrow" href="<?= $url(['p' => 'hjalp', 'a' => $a['slug']]) ?>">
                        <span class="hj-thumb">
                            <?php if ($hasMedia((string) $a['video']['poster'])): ?><img src="<?= $media($a['video']['poster']) ?>" alt="" loading="lazy"><?php endif; ?>
                            <span class="hj-play"><i></i></span>
                            <span class="hj-len"><?= $esc($a['video']['langd']) ?></span>
                        </span>
                        <span><b><?= $esc($a['titel']) ?></b><small><?= $esc(hjalp_sektion_titel($a['sektion'])) ?> · video</small></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div>
            <div class="hj-sec"><h2>Populära artiklar</h2></div>
            <ul class="hj-list">
                <?php foreach (hjalp_populara_synliga() as $a): ?>
                    <li><a href="<?= $url(['p' => 'hjalp', 'a' => $a['slug']]) ?>"><?= $esc($a['titel']) ?><span><?= $esc(hjalp_sektion_titel($a['sektion'])) ?></span></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <div class="hj-foot"><span>Hittar du inte svaret? Fråga din administratör eller <a href="<?= $supportUrl() ?>">Kontakta support</a>.</span></div>

<?php elseif ($vy === 'sok'): ?>
    <p class="hj-crumb"><a href="<?= $url(['p' => 'hjalp']) ?>">Hjälp</a><span>›</span><span>Sökresultat</span></p>
    <form class="hj-search is-focus" method="get" action="<?= $esc(flow_url('index.php')) ?>" role="search" style="margin-bottom:18px;max-width:860px">
        <input type="hidden" name="p" value="hjalp">
        <input type="search" name="q" value="<?= $esc($q) ?>" aria-label="Sök i hjälpen">
    </form>
    <div class="hj-filters">
        <a href="<?= $url(['p' => 'hjalp', 'q' => $q]) ?>"<?= $sf === '' ? ' class="is-on"' : '' ?>>Alla <?= (int) count(hjalp_sok($q)) ?></a>
        <?php foreach (hjalp_sektioner() as $nyckel => $sek): ?>
            <?php if ($sek['under'] !== null) { continue; } ?>
            <a href="<?= $url(['p' => 'hjalp', 'q' => $q, 'sf' => $nyckel]) ?>"<?= $sf === $nyckel ? ' class="is-on"' : '' ?>><?= $esc($sek['titel']) ?> <?= (int) count(hjalp_sok($q, $nyckel)) ?></a>
        <?php endforeach; ?>
    </div>
    <p class="hj-lead"><?= $esc(hjalp_plural(count($sokResultat), 'träff', 'träffar')) ?> för «<?= $esc($q) ?>»</p>
    <?php if ($sokResultat === []): ?>
        <p class="hj-none">Inga träffar. Hittar du inte det du söker? <a href="<?= $supportUrl() ?>">Kontakta support</a>.</p>
    <?php else: ?>
        <ul class="hj-res">
            <?php foreach ($sokResultat as $a): ?>
                <li><div>
                    <div class="hj-kind">
                        <span class="k"><?= $a['video'] !== null ? 'Video · ' . $esc($a['video']['langd']) : 'Artikel' ?></span>
                        <span><?= $esc(hjalp_sektion_titel($a['sektion'])) ?></span>
                        <?php if ($admin && $a['status'] === 'utkast'): ?><span class="hj-draft">Utkast</span><?php endif; ?>
                    </div>
                    <h3><a href="<?= $url(['p' => 'hjalp', 'a' => $a['slug']]) ?>"><?= $esc($a['titel']) ?></a></h3>
                    <p><?= $esc($a['ingress']) ?></p>
                </div></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

<?php elseif ($vy === 'sektion'): ?>
    <p class="hj-crumb"><a href="<?= $url(['p' => 'hjalp']) ?>">Hjälp</a><span>›</span><span><?= $esc(hjalp_sektion_titel($sektion)) ?></span></p>
    <h1 class="hj-h1"><?= $esc(hjalp_sektion_titel($sektion)) ?></h1>
    <?php if (hjalp_sektion_artiklar($sektion) === []): ?>
        <p class="hj-none">Inga artiklar här än.</p>
    <?php endif; ?>
    <?php foreach (hjalp_sektion_nycklar($sektion) as $nyckel): ?>
        <?php $direkt = hjalp_sektion_direkt($nyckel); ?>
        <?php if ($direkt === []) { continue; } ?>
        <?php if ($nyckel !== $sektion): ?>
            <h2 class="hj-sec-h"><?= $esc(hjalp_sektion_titel($nyckel)) ?></h2>
        <?php endif; ?>
        <ul class="hj-list">
            <?php foreach ($direkt as $a): ?>
                <li><a href="<?= $url(['p' => 'hjalp', 'a' => $a['slug']]) ?>"><?= $esc($a['titel']) ?><span><?= $esc($a['minuter']) ?> min<?= $a['video'] !== null ? ' · video' : '' ?><?= $admin && $a['status'] === 'utkast' ? ' · Utkast' : '' ?></span></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endforeach; ?>

<?php elseif ($vy === 'artikel'): ?>
    <div class="hj-art">
        <aside class="hj-toc">
            <p class="hj-toc-h">Hjälp</p>
            <ul>
                <li><a href="<?= $url(['p' => 'hjalp']) ?>">Alla ämnen</a></li>
                <?php foreach (hjalp_sektioner() as $nyckel => $sek): ?>
                    <li class="grp"><?= $esc($sek['titel']) ?></li>
                    <?php foreach (hjalp_sektion_direkt($nyckel) as $a): ?>
                        <li><a href="<?= $url(['p' => 'hjalp', 'a' => $a['slug']]) ?>"<?= $a['slug'] === $artikel['slug'] ? ' class="is-on" aria-current="page"' : '' ?>><?= $esc($a['titel']) ?></a></li>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </ul>
        </aside>
        <div>
            <p class="hj-crumb"><a href="<?= $url(['p' => 'hjalp']) ?>">Hjälp</a><span>›</span><a href="<?= $url(['p' => 'hjalp', 's' => $artikel['sektion']]) ?>"><?= $esc(hjalp_sektion_titel($artikel['sektion'])) ?></a><span>›</span><span><?= $esc($artikel['titel']) ?></span></p>
            <h1 class="hj-h1"><?= $esc($artikel['titel']) ?></h1>
            <p class="hj-meta">
                <span class="tag"><?= $esc(hjalp_sektion_titel($artikel['sektion'])) ?></span>
                <span>Lästid <?= $esc($artikel['minuter']) ?> min</span>
                <?php if ($artikel['video'] !== null): ?><span>Video <?= $esc($artikel['video']['langd']) ?></span><?php endif; ?>
                <?php if ($admin && $artikel['status'] === 'utkast'): ?><span class="hj-draft">Utkast</span><?php endif; ?>
            </p>
            <p class="hj-lead"><?= $esc($artikel['ingress']) ?></p>

            <?php if ($artikel['video'] !== null && $hasMedia((string) $artikel['video']['fil'])): ?>
                <?php $vid = $artikel['video']; ?>
                <video class="hj-video" controls preload="metadata" playsinline poster="<?= $media($vid['poster']) ?>">
                    <source src="<?= $film($vid['fil']) ?>" type="video/mp4">
                    <track kind="subtitles" srclang="sv" label="Svenska" src="<?= $film(preg_replace('/\.mp4$/', '.vtt', $vid['fil']) ?? '') ?>">
                </video>
                <p class="hj-vnote">Skärminspelning från demon med påhittade uppgifter. Svenska undertexter.</p>
            <?php endif; ?>

            <ol class="hj-steps">
                <?php foreach ($artikel['steg'] as $steg): ?>
                    <li>
                        <h3><?= $esc($steg['rubrik']) ?></h3>
                        <p><?= hjalp_html($steg['text']) ?></p>
                        <?php if ($steg['bild'] !== null && $hasMedia((string) $steg['bild'])): ?>
                            <figure class="hj-shot">
                                <img loading="lazy" src="<?= $media($steg['bild']) ?>" alt="<?= $esc($steg['bildtext']) ?>">
                                <figcaption><?= $esc($steg['bildtext']) ?></figcaption>
                            </figure>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>

            <?php if ($artikel['tips'] !== null): ?>
                <div class="hj-tip"><b>Tips:</b> <?= hjalp_html($artikel['tips']) ?></div>
            <?php endif; ?>

            <?php $rel = hjalp_relaterade($artikel); ?>
            <?php if ($rel !== []): ?>
                <div class="hj-rel">
                    <h2>Relaterade artiklar</h2>
                    <ul>
                        <?php foreach ($rel as $r): ?>
                            <li><a href="<?= $url(['p' => 'hjalp', 'a' => $r['slug']]) ?>"><?= $esc($r['titel']) ?><span><?= $esc(hjalp_sektion_titel($r['sektion'])) ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php else: ?>
    <p class="hj-crumb"><a href="<?= $url(['p' => 'hjalp']) ?>">Hjälp</a><span>›</span><span>Sidan finns inte</span></p>
    <h1 class="hj-h1">Artikeln finns inte</h1>
    <p class="hj-lead"><a href="<?= $url(['p' => 'hjalp']) ?>">Gå till hjälpens startsida</a></p>
<?php endif; ?>
</div>
<?php
    return (string) ob_get_clean();
})();
