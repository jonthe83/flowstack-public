<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
/** @var array $entries */
$entries = $entries ?? [];
$loggPlatform = isset($felPlatform) ? (bool) $felPlatform : (function_exists('flow_status_scope') && flow_status_scope()['platform']); // fel.php sätter $felPlatform ur flow_status_scope()
if (!$loggPlatform && function_exists('flow_fellogg_customer_clean')) {
    $entries = array_map(static fn ($r) => is_array($r) ? flow_fellogg_customer_clean($r) : $r, $entries); // kund: rensas även här, inga sökvägar i källan
}
$stats = function_exists('flow_app_errors_stats') ? flow_app_errors_stats($entries) : ['count' => count($entries), 'first' => '', 'last' => ''];
$visaMig = function_exists('flow_fellogg_latest_visa_mig') ? flow_fellogg_latest_visa_mig() : null;
$visaFp = is_array($visaMig) ? trim((string) ($visaMig['fingerprint'] ?? $visaMig['bug_id'] ?? '')) : '';
$count = (int) ($stats['count'] ?? 0);
$first = trim((string) ($stats['first'] ?? ''));
$last = trim((string) ($stats['last'] ?? ''));
$opcacheLine = $loggPlatform && function_exists('flow_opcache_ini_line') ? flow_opcache_ini_line() : ''; // plattformsdata, aldrig till kund
// Effektiv gräns för Flow-kontrollen. Sidan kräver inloggning.
$memLimit = $loggPlatform ? (string) ini_get('memory_limit') : '';
$felQuery = $loggPlatform && isset($felQuery) && is_array($felQuery) ? $felQuery : ['typ' => '', 'tid' => '', 'dub' => '', 'q' => '', 'niva' => 'rod'];
$nivaCounts = function_exists('flow_fel_niva_counts') ? flow_fel_niva_counts($entries) : ['rod' => 0, 'gul' => 0, 'gron' => 0];
$nivaLabels = ['rod' => 'Röd', 'gul' => 'Gul', 'gron' => 'Grön'];
$felFiltering = ($felQuery['niva'] ?? 'rod') !== 'alla' || ($felQuery['typ'] ?? '') !== '' || ($felQuery['tid'] ?? '') !== '' || ($felQuery['dub'] ?? '') !== '' || ($felQuery['q'] ?? '') !== '';
$shown = 0;

ob_start();
?>
<div class="logg-pane">
    <?php if (empty($felEmbedded)): ?>
    <h1>Fellogg</h1>
    <?php endif; ?>
    <?php if ($loggPlatform): ?>
    <p class="logg-meta" data-php-memory-limit="<?= e($memLimit) ?>">
        <?= (int) $count ?> fel · <span data-fel-niva-counts><?php
        $nivaBits = [];
        foreach ($nivaLabels as $k => $label) {
            $nivaBits[] = $label . ' ' . (int) $nivaCounts[$k];
        }
        echo e(implode(' · ', $nivaBits));
        ?></span><?php if ($first !== ''): ?> · första <?= e($first) ?><?php endif; ?><?php if ($last !== ''): ?> · senaste <?= e($last) ?><?php endif; ?><?php if ($opcacheLine !== ''): ?> · <?= e($opcacheLine) ?><?php endif; ?>
    </p>
    <?php endif; ?>
    <?php if ($entries === []): ?>
        <p class="logg-empty" data-fel-empty><?= !empty($felPlatform) ? 'Inget i loggen.' : 'Inga röda fel de senaste 48 timmarna. Allt verkar vara frid och fröjd!' ?></p>
    <?php else: ?>
        <?php
        foreach ($entries as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hidden = $loggPlatform && function_exists('flow_fel_entry_matches') && !flow_fel_entry_matches($row, $felQuery);
            if (!$hidden) {
                $shown++;
            }
        }
        ?>
        <p class="logg-empty" data-fel-empty<?= $shown > 0 ? ' hidden' : '' ?>><?= $felFiltering ? 'Inget matchar filtret.' : 'Inget i loggen.' ?></p>
        <ul class="list links-list logg-list" data-fel-list>
            <?php foreach ($entries as $row): ?>
                <?php
                if (!is_array($row)) {
                    continue;
                }
                $time = trim((string) ($row['time'] ?? $row['last'] ?? ''));
                $surface = trim((string) ($row['surface'] ?? ''));
                $message = trim((string) ($row['message'] ?? ''));
                $rowCount = max(1, (int) ($row['count'] ?? 1));
                $rowFp = trim((string) ($row['fingerprint'] ?? ''));
                $isVisa = $visaFp !== '' && $rowFp !== '' && hash_equals($visaFp, $rowFp);
                $diagBits = [];
                $methodBit = trim((string) ($row['method'] ?? ''));
                $urlBit = trim((string) ($row['url'] ?? ''));
                if ($methodBit !== '' || $urlBit !== '') {
                    $diagBits[] = trim($methodBit . ' ' . $urlBit);
                }
                $reasonBit = trim((string) ($row['reason'] ?? ''));
                if ($reasonBit !== '') {
                    $diagBits[] = $reasonBit;
                }
                // Äldre rader kan ha order (adress) och user_name (namn): persondata, visas inte.
                if ((int) ($row['order_id'] ?? 0) > 0) {
                    $diagBits[] = 'order ' . (int) $row['order_id'];
                }
                $actorBit = trim((string) ($row['actor'] ?? ''));
                if ($actorBit !== '') {
                    $diagBits[] = $actorBit;
                }
                if (isset($row['curl_errno']) && (string) $row['curl_errno'] !== '') {
                    $curlBit = 'curl ' . (int) $row['curl_errno'];
                    $curlErrorBit = trim((string) ($row['curl_error'] ?? ''));
                    if ($curlErrorBit !== '') {
                        $curlBit .= ' ' . $curlErrorBit;
                    }
                    $diagBits[] = $curlBit;
                }
                $diag = implode(' · ', $diagBits);
                $rowFirst = trim((string) ($row['first'] ?? ''));
                $rowLast = trim((string) ($row['last'] ?? $time));
                $fileBit = trim((string) ($row['file'] ?? ''));
                $lineNo = (int) ($row['line'] ?? 0);
                $actionBit = trim((string) ($row['action'] ?? ''));
                $pathBit = trim((string) ($row['path'] ?? ''));
                $stack = trim((string) ($row['stack'] ?? ''));
                $hidden = $loggPlatform && function_exists('flow_fel_entry_matches') && !flow_fel_entry_matches($row, $felQuery);
                $niva = function_exists('flow_log_severity') ? flow_log_severity($row) : 'gul';
                $search = function_exists('flow_fel_search_blob') ? flow_fel_search_blob($row) : '';
                ?>
                <li data-fel-row data-surface="<?= e($surface) ?>" data-niva="<?= e($niva) ?>" data-count="<?= (int) $rowCount ?>" data-time="<?= e($time) ?>" data-search="<?= e($search) ?>"<?= $hidden ? ' hidden' : '' ?>>
                    <details class="logg-item">
                        <summary class="link-row logg-row">
                            <span>
                                <b class="logg-niva logg-niva-<?= e($niva) ?>"><?= e($nivaLabels[$niva] ?? $niva) ?></b>
                                <?php if ($rowCount > 1): ?><b>×<?= (int) $rowCount ?></b><?php endif; ?>
                                <?php if ($isVisa): ?><b>visa mig</b><?php endif; ?>
                                <?php if ($time !== ''): ?><b><?= e($time) ?></b><?php endif; ?>
                                <?php if ((string) ($row['tenant_name'] ?? '') !== ''): ?><b data-fel-kund><?= e((string) $row['tenant_name']) ?></b><?php endif; ?>
                                <?php if ($surface !== ''): ?><i><?= e($surface) ?></i><?php endif; ?>
                                <?php if ($message !== ''): ?><?= e($message) ?><?php endif; ?>
                                <?php if ($diag !== ''): ?> <small><?= e($diag) ?></small><?php endif; ?>
                            </span>
                        </summary>
                        <div class="logg-detail">
                            <?php if ($rowCount > 1): ?><p>×<?= (int) $rowCount ?> förekomster<?php if ($rowFirst !== ''): ?> · första <?= e($rowFirst) ?><?php endif; ?><?php if ($rowLast !== ''): ?> · senaste <?= e($rowLast) ?><?php endif; ?></p><?php endif; ?>
                            <?php if ($fileBit !== '' || $lineNo > 0): ?>
                                <p>Plats <?= e($fileBit) ?><?php if ($lineNo > 0): ?>:<?= (int) $lineNo ?><?php endif; ?></p>
                            <?php endif; ?>
                            <?php if ((string) ($row['sql_caller'] ?? '') !== ''): ?><p>Anropare <?= e((string) $row['sql_caller']) ?></p><?php endif; ?>
                            <?php if ((string) ($row['sql_norm'] ?? '') !== ''): ?><p>SQL (utan värden) <code><?= e((string) $row['sql_norm']) ?></code></p><?php endif; ?>
                            <?php if ($actionBit !== ''): ?><p>Åtgärd <?= e($actionBit) ?></p><?php endif; ?>
                            <?php if ($pathBit !== '' && $pathBit !== $urlBit): ?><p>Sökväg <?= e($pathBit) ?></p><?php endif; ?>
                            <?php if ($rowFp !== ''): ?><p>Fingeravtryck <?= e($rowFp) ?></p><?php endif; ?>
                            <?php if ($loggPlatform): ?>
                            <p>Stacktrace</p>
                            <?php if ($stack !== ''): ?>
                                <pre class="logg-stack"><?= e($stack) ?></pre>
                            <?php else: ?>
                                <p class="logg-stack-empty">Ingen stacktrace i den här raden.</p>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<?php
return ob_get_clean();
