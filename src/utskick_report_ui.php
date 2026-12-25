<?php

declare(strict_types=1);

/** Utskick: rapportens jämförelse och listan över dem som öppnat eller klickat (bara kunder, tenant 2 och uppåt). Ingen SQL. CSS: assets/css/utskick-segment.css. */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_report.php';
require_once __DIR__ . '/utskick_segment_ui.php';

const FLOW_UTSKICK_PEOPLE_PAGE = 50;

function flow_utskick_percent(float $n): string
{
    return str_replace('.', ',', (string) round($n, 1));
}

/** Skillnaden i procentenheter, med tecken. */
function flow_utskick_diff(float $now, float $then): string
{
    $d = round($now - $then, 1);

    return $d == 0.0 ? '±0' : ($d > 0 ? '+' : '−') . flow_utskick_percent(abs($d));
}

/** @param array<string,mixed> $report */
function flow_utskick_compare_html(int $id, array $report): string
{
    if ((int) $report['sent'] === 0) {
        return '';
    }
    $cmp = flow_utskick_report_compare($id, $report);
    ob_start();
    ?>
<section class="utsk-panel" data-view="jamforelse">
    <h2 class="notis-section">Jämfört med tidigare</h2>
    <?php if ($cmp === null): ?>
    <p class="notis-lead">Det finns inget tidigare utskick att jämföra med.</p>
    <?php else: ?>
    <p class="notis-lead">Förra utskicket var <a class="utsk-rep-link" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'statistik', 'id' => (string) $cmp['prev']['id']])) ?>"><?= e($cmp['prev']['name']) ?></a>. <?= $cmp['count'] === 1 ? 'Genomsnittet bygger på det utskicket.' : 'Genomsnittet bygger på de ' . $cmp['count'] . ' senaste före det här.' ?> Andelarna räknas på skickade brev, och skillnaden visas i procentenheter.</p>
    <div class="utsk-rep-cards">
        <?php foreach (['opens' => 'Öppnade', 'clicks' => 'Klickade', 'unsub' => 'Avregistrerade'] as $key => $label): $m = $cmp['metrics'][$key]; ?>
        <article class="utsk-rep-card" data-metric="<?= e($key) ?>">
            <h3><?= e($label) ?></h3>
            <p class="utsk-rep-now"><?= flow_utskick_percent($m['now']) ?> %</p>
            <dl>
                <?php foreach (['prev' => 'Förra', 'avg' => 'Genomsnitt'] as $k => $name): ?>
                <div><dt><?= $name ?></dt><dd><?= flow_utskick_percent($m[$k]) ?> %<span class="utsk-rep-diff"><?= flow_utskick_diff($m['now'], $m[$k]) ?></span></dd></div>
                <?php endforeach; ?>
            </dl>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
    <?php

    return (string) ob_get_clean();
}

/** @param array<string,mixed> $report */
function flow_utskick_people_html(int $id, array $report): string
{
    if ((int) $report['unique_opens'] + (int) $report['unique_clicks'] === 0) {
        return '';
    }
    $filter = in_array($_GET['visa'] ?? '', ['oppnat', 'klickat'], true) ? (string) $_GET['visa'] : '';
    $page = max(1, min(100000, is_scalar($_GET['sida'] ?? null) ? (int) $_GET['sida'] : 1));
    $read = static fn (int $sida): ?array => flow_utskick_report_people($id, $filter, ($sida - 1) * FLOW_UTSKICK_PEOPLE_PAGE, FLOW_UTSKICK_PEOPLE_PAGE);
    $list = $read($page);
    $last = max(1, (int) ceil(($list['total'] ?? 0) / FLOW_UTSKICK_PEOPLE_PAGE));
    if ($page > $last) { // gammal länk: visa sista sidan
        $page = $last;
        $list = $read($page);
    }
    $href = static fn (string $visa, int $sida = 1): string => flow_nyhetsbrev_href_page(['vy' => 'statistik', 'id' => (string) $id, 'visa' => $visa, 'sida' => $sida > 1 ? (string) $sida : '']);
    ob_start();
    ?>
<section class="utsk-panel" data-view="rapport-kontakter">
    <h2 class="notis-section">Vilka öppnade och klickade</h2>
    <nav class="utsk-rep-filter" aria-label="Visa mottagare">
        <?php foreach (['' => 'Alla', 'oppnat' => 'Öppnade ' . (int) $report['unique_opens'], 'klickat' => 'Klickade ' . (int) $report['unique_clicks']] as $key => $label): ?>
        <a class="chip<?= $filter === $key ? ' chip-primary is-on' : '' ?>"<?= $filter === $key ? ' aria-current="true"' : '' ?> href="<?= e($href($key)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($list === null): ?>
    <p class="notis-lead">Listan gick inte att läsa just nu. Ladda om sidan.</p>
    <?php else: ?>
    <?php if ($list['hidden'] > 0): ?>
    <p class="notis-lead"><?= $list['hidden'] ?> av <?= $list['total'] + $list['hidden'] ?> visas inte, eftersom du inte har behörighet till dem i Kontakter.</p>
    <?php endif; ?>
    <?php if ($list['rows'] === [] && $list['hidden'] === 0): ?>
    <p class="notis-lead">Ingen att visa här.</p>
    <?php elseif ($list['rows'] !== []): ?>
    <ul class="utsk-seg-saved">
        <?php foreach ($list['rows'] as $p): ?>
        <?php
            $who = '<strong>' . e($p['name'] !== '' ? $p['name'] : $p['email']) . '</strong>'
                . '<span>' . e(implode(' · ', array_filter([$p['name'] !== '' ? $p['email'] : '', $p['gone'] ? 'Får inte fler utskick' : '']))) . '</span>';
        ?>
        <li>
            <?= $p['contact_id'] !== '' ? '<a href="' . e(flow_utskick_contact_href($p['contact_id'])) . '">' . $who . '</a>' : '<p>' . $who . '</p>' ?>
            <div class="utsk-rep-did"><?php if ($p['clicks'] > 0): ?><b><?= $p['clicks'] ?> klick</b><?php endif; ?><span><?= $p['opened_at'] !== '' ? 'Öppnat ' . e($p['opened_at']) : 'Öppning ej registrerad' ?></span></div>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($last > 1): ?>
    <nav class="utsk-rep-pages" aria-label="Sidor">
        <?php if ($page > 1): ?><a class="chip" href="<?= e($href($filter, $page - 1)) ?>">Föregående</a><?php endif; ?>
        <span>Sida <?= $page ?> av <?= $last ?></span>
        <?php if ($page < $last): ?><a class="chip" href="<?= e($href($filter, $page + 1)) ?>">Nästa</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</section>
    <?php

    return (string) ob_get_clean();
}
