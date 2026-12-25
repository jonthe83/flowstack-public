<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/platform_status/PlatformStatusDomain.php';
require_once dirname(__DIR__) . '/dbsize/DbSizeDomain.php';

/**
 * Driftstatus, databasstatus och klicktest överst på Fellogg-fliken. Bara läsning ur flow_*-funktionerna
 * (docs/fellogg-plattformsstatus.md); sidan gör inga egna rättighetskontroller eller SQL-frågor. Tider är Europe/Stockholm.
 *
 * @var array{platform:bool, tenant:int}|null $felScope
 */
$felScope = isset($felScope) && is_array($felScope) ? $felScope : flow_status_scope();
$klickDet = (bool) ($felScope['details'] ?? $felScope['platform']);
$drift = flow_drift_status_for($felScope);
$dbs = flow_db_status_for($felScope);
// Plattformens klicktest visas bara för plattformsadmin, aldrig för kund eller demogäst (#1926).
$klickShow = $felScope['platform'];
$klickProg = $klickShow ? flow_klicktest_programs_for($felScope) : [];
$klickMail = flow_klicktest_mail_for($felScope, 30);
$klickKey = static fn (array $r): string => (int) ($r['tenant_id'] ?? 0) . '|' . (string) $r['program'];
// Per program: senaste körningen med detaljer och upp till 5 tidigare körningar (nyast först). Gränsen görs per program i repositoryt.
$klickByProg = [];
$klickPrev = [];
$klickStat = ['day' => null, 'week' => null];
if ($klickShow) {
    foreach (flow_klicktest_latest_runs_for($felScope, 50) as $k) {
        $klickByProg[$klickKey($k['run'])] = $k;
    }
    foreach (flow_klicktest_previous_for($felScope, 5) as $h) {
        $klickPrev[$klickKey($h)][] = $h;
    }
    $klickStat = ['day' => flow_klicktest_stats_for($felScope, 'day'), 'week' => flow_klicktest_stats_for($felScope, 'week')];
}
// Radordning 1–10 (numret), icke-numrerade sist i namnordning.
$klickNr = static fn (string $p): int => preg_match('/^\d+/', $p, $m) === 1 ? (int) $m[0] : PHP_INT_MAX;
usort($klickProg, static fn (array $a, array $b): int => [$klickNr((string) $a['program']), (string) $a['program']] <=> [$klickNr((string) $b['program']), (string) $b['program']]);
// N = aktiva katalogprogram (reserv: alla program med körning), R = program vars senaste körning inte är ok. Aldrig körda räknas inte som röda.
$klickCat = count(array_filter($klickProg, static fn (array $r): bool => $r['in_catalog']));
$klickN = $klickCat > 0 ? $klickCat : count($klickProg);
$klickR = count(array_filter($klickProg, static fn (array $r): bool => $r['created_at'] !== null && $r['result'] !== 'ok'));
// Escapar allt; GitHub-ärendelänkar (bara https://github.com/<ägare>/<repo>/issues/<n>) blir länkar.
$klickText = static fn (string $t): string => implode('', array_map(
    static fn (string $part): string => preg_match('#^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/\d+$#', $part) === 1
        ? '<a href="' . e($part) . '" target="_blank" rel="noopener noreferrer">' . e($part) . '</a>'
        : e($part),
    preg_split('#(https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/\d+)(?![A-Za-z0-9_])#', $t, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: []
));
$fsOk = static fn (array $r): bool => (int) ($r['http_code'] ?? 0) >= 200 && (int) ($r['http_code'] ?? 0) < 400;
$fsConc = static fn (array $r): bool => ($r['conclusion'] ?? '') === 'success';
$fsBadge = static fn (bool $ok): string => $ok ? '<b class="logg-niva logg-niva-gron">Grön</b>' : '<b class="logg-niva logg-niva-rod">Röd</b>';
$fsLink = static fn (array $r): string => (string) ($r['run_url'] ?? '') !== '' ? ' <a href="' . e((string) $r['run_url']) . '" target="_blank" rel="noopener noreferrer">länk</a>' : '';
$fsStepBadge = static fn (string $st): string => match ($st) {
    'ok' => '<b class="logg-niva logg-niva-gron">Grön</b>',
    'fail' => '<b class="logg-niva logg-niva-rod">Röd</b>',
    'skip' => '<b class="logg-niva">Hoppad</b>',
    default => '–',
};
// «X röda av Z körda tester <period> (±U %)». Parentesen utelämnas utan jämförelsedata; grön när andelen röda minskat, röd när den ökat.
$klickLine = static function (?array $st, string $period, string $vs): string {
    if ($st === null) {
        return '';
    }
    $t = e((string) $st['red']) . ' röda av ' . e((string) $st['ran']) . ' körda tester ' . e($period);
    if ($st['delta'] !== null) {
        $cls = round((float) $st['delta'], 1) < 0 ? ' logg-niva-gron' : (round((float) $st['delta'], 1) > 0 ? ' logg-niva-rod' : '');
        $t .= ' (<b class="logg-niva' . $cls . '" title="jämfört med ' . e($vs) . ', andel röda">' . e(flow_klicktest_delta_text((float) $st['delta'])) . '</b>)';
    }

    return '<p class="logg-meta">' . $t . '</p>';
};
$fsEmpty = $felScope['platform'] && $drift['ci'] === [] && $drift['deploy'] === [] && $drift['ping'] === [];

ob_start();
?>
<section class="logg-pane" data-fel-status>
    <h2>Driftstatus</h2>
    <?php if ($fsEmpty): ?>
        <p class="logg-empty">Inga resultat från GitHub ännu – webhooken är inte konfigurerad</p>
    <?php endif; ?>
    <?php if ($drift['ping'] !== []): ?>
        <div class="response-card"><table>
            <thead><tr><th>Domän</th><th>Status</th><th>HTTP</th><th>ms</th><th>Tid</th></tr></thead>
            <tbody>
            <?php foreach ($drift['ping'] as $r): ?>
                <tr><td><?= e((string) ($r['domain'] ?? '')) ?></td><td><?= $fsBadge($fsOk($r)) ?></td><td><?= (int) ($r['http_code'] ?? 0) ?></td><td><?= (int) ($r['response_ms'] ?? 0) ?></td><td><?= e((string) ($r['created_at'] ?? '')) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    <?php if ($felScope['platform']): ?>
        <?php require_once dirname(__DIR__) . '/mail_google/key_probe.php'; $gkFlash = isset($_GET['gnyckel']) ? flow_google_key_probe_flash((string) $_GET['gnyckel']) : ''; ?>
        <?php if ($gkFlash !== ''): ?><p class="flash" role="status"><?= e($gkFlash) ?></p><?php endif; ?>
        <?php if (is_array($drift['google_key'] ?? null)): ?><p class="logg-meta" data-fel-google-key><?= e(flow_google_key_probe_line($drift['google_key'])) ?></p><?php endif; ?>
        <?php if (flow_google_dwd_enabled()): ?>
            <form method="post" action="<?= e(flow_url('index.php')) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="fel.google_nyckel">
                <button class="btn" type="submit" data-fel-google-key-test>Testa Google-nyckel</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($felScope['platform'] && $drift['ci'] !== []): ?>
        <h3>CI och nattkörning (main)</h3>
        <div class="response-card"><table>
            <thead><tr><th>Workflow</th><th>Status</th><th>Föll</th><th>Tid</th></tr></thead>
            <tbody>
            <?php foreach ($drift['ci'] as $r): ?>
                <tr><td><?= e((string) ($r['workflow'] ?? '')) ?><?= $fsLink($r) ?></td><td><?= $fsBadge($fsConc($r)) ?></td><td><?= e((string) ($r['failed_jobs'] ?? '')) ?></td><td><?= e((string) ($r['created_at'] ?? '')) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    <?php if ($felScope['platform'] && $drift['deploy'] !== []): ?>
        <h3>Senaste deployer</h3>
        <div class="response-card"><table>
            <thead><tr><th>Workflow</th><th>Resultat</th><th>Sha</th><th>Tid</th></tr></thead>
            <tbody>
            <?php foreach ($drift['deploy'] as $r): ?>
                <tr><td><?= e((string) ($r['workflow'] ?? '')) ?><?= $fsLink($r) ?></td><td><?= $fsBadge($fsConc($r)) ?></td><td><?= e(substr((string) ($r['sha'] ?? ''), 0, 7)) ?></td><td><?= e((string) ($r['created_at'] ?? '')) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>

    <h2>Databasstatus</h2>
    <p class="logg-meta" data-fel-db-status>
        Anslutning <?= $dbs['ok'] ? 'OK' : 'fel' ?> · svarstid <?= e((string) $dbs['ms']) ?> ms
        <?php if ($felScope['platform']): ?>
            <?php if ($dbs['total_bytes'] !== null): ?> · <?= e(flow_db_size_mb($dbs['total_bytes'])) ?> MB · <?= count($dbs['tables']) ?> tabeller<?php endif; ?>
        <?php else: ?>
            <?php
            $dbRows = array_sum(array_column($dbs['shared'], 'rows'));
            $dbBytes = (int) array_sum(array_column($dbs['shared'], 'est_bytes')) + (int) $dbs['total_bytes'];
            $dbOwn = count($dbs['tables']);
            ?>
            <?php if ($dbRows > 0 || $dbOwn > 0): ?> · ca <?= e(flow_db_size_mb($dbBytes)) ?> MB (uppskattat, dina data) · <?= e(number_format($dbRows, 0, ',', ' ')) ?> rader<?php if ($dbOwn > 0): ?> · <?= $dbOwn ?> egna tabeller<?php endif; ?>
            <?php else: ?> · inga egna data ännu<?php endif; ?>
        <?php endif; ?>
        <?php if ($dbs['tenants'] !== null): ?> · <?= (int) $dbs['tenants'] ?> kunder<?php endif; ?>
    </p>

    <?php if ($klickShow): ?>
        <h2>Klicktest av demon</h2>
        <?php if ($klickProg === [] && $klickMail === []): ?>
            <p class="logg-empty">Inga klicktester rapporterade ännu.</p>
        <?php endif; ?>
        <?= $klickLine($klickStat['day'], 'senaste dygnet', 'föregående dygn') ?>
        <?= $klickLine($klickStat['week'], 'senaste veckan', 'föregående vecka') ?>
        <?php if ($klickProg !== []): ?>
        <details class="klicktest-run">
            <summary>Program (<?= (int) $klickN ?>) · <?= (int) $klickR ?> röda</summary>
            <?php foreach ($klickProg as $r): ?>
                <?php
                $p = (string) $r['program'];
                $k = $klickByProg[$klickKey($r)] ?? null;
                $ru = $k['run'] ?? null;
                $name = (string) $r['name'] !== '' ? (string) $r['name'] : ($ru !== null && (string) $ru['program_name'] !== '' ? (string) $ru['program_name'] : $p);
                // Körd = körning kvar eller något steg med status (en gallrad körning ger inte «Ej körd» när schemat har resultat).
                $ran = $r['created_at'] !== null || array_filter($r['steps'], static fn (array $s): bool => (string) $s['last_status'] !== '') !== [];
                $prog_ok = $r['created_at'] !== null ? $r['result'] === 'ok' : array_filter($r['steps'], static fn (array $s): bool => $s['last_status'] === 'fail') === [];
                // Nästa: tidigaste next_run bland stegen, annars programmets.
                $nexts = array_filter(array_column($r['steps'], 'next_run'), static fn ($v): bool => $v !== null && $v !== '');
                $next = $nexts !== [] ? min($nexts) : (string) ($r['next_run'] ?? '');
                // Katalogprogram med schemarader (ej nattliga) visar stegen ur schemat; annars stegen ur senaste körningen.
                $useSched = $r['in_catalog'] && !$r['nightly'] && $r['steps'] !== [];
                $runSteps = $k['steps'] ?? [];
                $runByNr = [];
                foreach ($runSteps as $s) {
                    $runByNr[(int) $s['nr']] = $s;
                }
                $rows = $useSched ? $r['steps'] : $runSteps;
                // Hastighet (bara plattform): egen fyndtyp, styr varken grön/röd eller intervall.
                $slow = [];
                if ($klickDet) {
                    foreach ($runSteps as $x) {
                        $sp = $x['load_ms'] !== null ? flow_klicktest_speed((int) $x['load_ms']) : '';
                        if ($sp === 'gul' || $sp === 'rod') {
                            $slow[] = $x + ['speed' => $sp];
                        }
                    }
                }
                $speedY = count(array_filter($slow, static fn (array $x): bool => $x['speed'] === 'gul'));
                $speedR = count($slow) - $speedY;
                ?>
                <details class="klicktest-run">
                    <summary title="<?= e($name) ?>"><b><?= e(flow_klicktest_program_nr($p)) ?></b> <?= e($name) ?> <?= $ran ? $fsBadge($prog_ok) : '<b class="logg-niva">Ej körd</b>' ?> · <?= (int) $r['fail_count'] ?> fel · nästa <?= e($next) ?></summary>
                    <?php if ($klickDet): ?>
                    <p class="logg-meta"><?= e($name) ?> · intervall <?= (int) $r['interval_days'] ?> dagar · nästa körning <?= e((string) ($r['next_run'] ?? '')) ?> · körd <?= e((string) ($r['created_at'] ?? '')) ?> · på tur <?= $r['due'] ? 'Ja' : 'Nej' ?></p>
                    <?php endif; ?>
                    <?php if ($klickDet && $ru !== null): ?>
                        <?php if ((string) $ru['created_at'] !== (string) $r['created_at']): ?>
                            <p class="logg-meta">Detaljerna gäller en äldre körning (<?= e((string) $ru['created_at']) ?>).</p>
                        <?php endif; ?>
                        <p class="logg-meta"><?= (int) $ru['ok_count'] ?> ok av <?= (int) $ru['steps_total'] ?> steg · hoppade <?= (int) $ru['skipped'] ?> · allvarliga <?= (int) $ru['severe'] ?></p>
                        <?php if ((string) $ru['summary'] !== ''): ?><p><?= $klickText((string) $ru['summary']) ?></p><?php endif; ?>
                    <?php elseif ($klickDet && $ran): ?>
                        <p class="logg-meta">Ingen detaljinfo för senaste körningen.</p>
                    <?php endif; ?>
                    <?php if ($klickDet && $ru !== null): ?>
                        <p class="logg-meta" data-klicktest-speed>Hastighet: <?= $speedY ?> gula, <?= $speedR ?> röda</p>
                        <?php if ($slow !== []): ?>
                            <ul class="logg-meta">
                                <?php foreach ($slow as $x): ?>
                                    <li>Steg <?= (int) $x['nr'] ?> · <?= e((string) $x['action']) ?> · <?= e((string) $x['url']) ?> · <?= (int) $x['load_ms'] ?> ms<?= isset($x['lanes_active']) ? ' (' . (int) $x['lanes_active'] . ' ' . ((int) $x['lanes_active'] === 1 ? 'fil' : 'filer') . ' aktiva)' : '' ?> <?= $x['speed'] === 'rod' ? '<b class="logg-niva logg-niva-rod">Röd</b>' : '<b class="logg-niva logg-niva-gul">Gul</b>' ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($rows !== []): ?>
                        <div class="response-card"><table>
                            <thead><tr><th>Nr</th><th>Åtgärd</th><th>Senast</th><th>Intervall (dagar)</th><th>Nästa</th><?php if ($klickDet): ?><th>Laddtid</th><th>Notering</th><?php endif; ?></tr></thead>
                            <tbody>
                            <?php foreach ($rows as $s): $rs = $useSched ? ($runByNr[(int) $s['nr']] ?? null) : $s; $act = (string) $s['action']; ?>
                                <tr>
                                    <td><?= (int) $s['nr'] ?></td>
                                    <td><?= e($act !== '' ? $act : (string) ($rs['action'] ?? '')) ?><?= $klickDet && ($rs['severity'] ?? '') === 'allvarlig' && ($rs['status'] ?? '') === 'fail' ? ' <b class="logg-niva logg-niva-rod">Allvarlig</b>' : '' ?></td>
                                    <td><?= $fsStepBadge((string) ($useSched ? $s['last_status'] : $s['status'])) ?></td>
                                    <td><?= $useSched ? e(number_format((float) $s['interval_days'], 1, ',', '')) : '–' ?></td>
                                    <td><?= $useSched ? e((string) ($s['next_run'] ?? '')) : '–' ?></td>
                                    <?php if ($klickDet): ?><?php $lm = isset($rs['load_ms']) ? (int) $rs['load_ms'] : null; $sp = flow_klicktest_speed($lm); ?><td><?= $lm === null ? '–' : $lm . ' ms' . (isset($rs['lanes_active']) ? ' · ' . (int) $rs['lanes_active'] . ' f' : '') . ($sp === 'rod' ? ' <b class="logg-niva logg-niva-rod">Röd</b>' : ($sp === 'gul' ? ' <b class="logg-niva logg-niva-gul">Gul</b>' : '')) ?></td><td><?= ($rs['status'] ?? '') === 'fail' ? $klickText((string) ($rs['note'] ?? '')) : '' ?></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                    <?php if ($klickDet && $ru !== null && array_filter($runSteps, static fn (array $x): bool => $x['status'] === 'fail') === []): ?>
                        <p class="logg-meta">Inga fel i senaste körningen.</p>
                    <?php endif; ?>
                    <?php if ($klickDet && ($klickPrev[$klickKey($r)] ?? []) !== []): ?>
                        <p class="logg-meta">Tidigare körningar</p>
                        <ul class="logg-meta">
                            <?php foreach ($klickPrev[$klickKey($r)] as $h): ?>
                                <li><?= e((string) $h['created_at']) ?> · <?= $fsBadge($h['result'] === 'ok') ?> · <?= (int) $h['fail_count'] ?> fel</li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </details>
        <?php endif; ?>
        <?php if ($klickDet && $klickMail !== []): ?>
            <h3>Mejlkontroll</h3>
            <div class="response-card"><table>
                <thead><tr><th>Riktning</th><th>Program</th><th>Ämne</th><th>Skickad</th><th>Utfall</th></tr></thead>
                <tbody>
                <?php foreach ($klickMail as $m): ?>
                    <tr><td><?= $m['direction'] === 'in' ? 'In' : 'Ut' ?></td><td><?= e((string) $m['program']) ?></td><td><?= e((string) $m['subject']) ?></td><td><?= e((string) ($m['sent_at'] ?? '')) ?></td><td><?= in_array($m['outcome'], ['skrappost', 'saknas', 'ej_inkommit'], true) ? '<b class="logg-niva logg-niva-rod">' . e((string) $m['outcome']) . '</b>' : e((string) $m['outcome']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php
return ob_get_clean();
