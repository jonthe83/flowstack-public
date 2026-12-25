<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/dbsize/DbSizeDomain.php';

$report = flow_db_size_report();

ob_start();
?>
<div class="logg-pane">
    <h2>Databasens storlek</h2>
    <?php if ($report === null): ?>
        <p class="logg-empty">Bara admin, eller så går databasen inte att läsa.</p>
    <?php else: ?>
        <p class="logg-meta">Anslutning <?= $report['ok'] ? 'OK' : 'fel' ?> · svarstid <?= e(number_format($report['ms'], 1, ',', ' ')) ?> ms</p>
        <?php if ($report['scope'] === 'platform'): ?>
            <p class="logg-meta">Hela databasen: totalt <?= e(flow_db_size_mb($report['total_bytes'])) ?> MB · <?= count($report['tables']) ?> tabeller · <?= (int) $report['tenants'] ?> kunder<?= $report['detail'] ? '' : ' · uppdelning data/index saknas i den här databasen' ?></p>
        <?php else: ?>
            <p class="logg-meta">Dina tabeller<?= $report['prefix'] !== '' ? ' (' . e($report['prefix']) . '…)' : '' ?>: <?= e(flow_db_size_mb($report['total_bytes'])) ?> MB · <?= count($report['tables']) ?> tabeller</p>
        <?php endif; ?>
        <div class="response-card"><table>
            <thead><tr><th>Tabell</th><th>Rader</th><th>Data MB</th><th>Index MB</th></tr></thead>
            <tbody>
            <?php foreach ($report['tables'] as $t): ?>
                <tr><td><?= e((string) $t['name']) ?></td><td><?= (int) $t['rows'] ?></td><td><?= e(flow_db_size_mb($t['data_bytes'])) ?></td><td><?= e(flow_db_size_mb($t['index_bytes'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($report['scope'] !== 'platform' && $report['shared'] !== []): ?>
            <h2>Dina rader i delade tabeller (uppskattat)</h2>
            <div class="response-card"><table>
                <thead><tr><th>Tabell</th><th>Dina rader</th><th>Uppskattat MB</th></tr></thead>
                <tbody>
                <?php foreach ($report['shared'] as $t): ?>
                    <tr><td><?= e((string) $t['name']) ?></td><td><?= (int) $t['rows'] ?></td><td><?= e(flow_db_size_mb($t['est_bytes'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if ($report['log_kinds'] !== []): ?>
            <h2>log_lines per kind</h2>
            <div class="response-card"><table>
                <thead><tr><th>Kind</th><th>Rader</th><th>Payload MB</th></tr></thead>
                <tbody>
                <?php foreach ($report['log_kinds'] as $k): ?>
                    <tr><td><?= e($k['kind']) ?></td><td><?= (int) $k['rows'] ?></td><td><?= e(flow_db_size_mb($k['bytes'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php
return ob_get_clean();
