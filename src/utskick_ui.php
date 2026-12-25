<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_audience.php';
require_once __DIR__ . '/utskick_report.php';
require_once __DIR__ . '/utskick_dns.php';

/** @param array<string, mixed> $row */
function flow_utskick_editor_extra(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $self = flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id]);
    $report = flow_nyhetsbrev_href_page(['vy' => 'statistik', 'id' => (string) $id]);
    $on = flow_utskick_real_send_enabled();
    $admin = function_exists('flow_is_admin') && flow_is_admin();
    $status = (string) ($row['status'] ?? 'utkast');
    $default = flow_utskick_test_default();
    ob_start();
    ?>
<?php
    $testTo = $default !== '' ? [$default, str_replace('@', '+namn@', $default)] : [];
    $testSubject = trim((string) ($row['subject'] ?? ''));
    $testFrom = flow_utskick_campaign_from_email($row);
    $testFromName = flow_utskick_campaign_from_name($row);
    $testSes = flow_utskick_ses_configured();
    $testVisual = (string) ($row['editor'] ?? 'block') === 'design';
    $testEmpty = $testVisual && trim((string) ($row['design_html'] ?? '')) === '';
    ?>
<section class="utsk-panel" data-view="test">
    <h2 class="notis-section">Skicka test</h2>
    <ul class="utsk-test-list" data-test="vad">
        <li>Ämne: <b><?= e($testSubject !== '' ? $testSubject : 'inget ämne') ?></b> (förnamn blir namnet nedan, annars «du»)</li>
        <li>Avsändare: <b><?= e($testFromName !== '' ? $testFromName . ' <' . $testFrom . '>' : $testFrom) ?></b></li>
        <li>Till: <b><?= $testTo !== [] ? e(implode(', ', $testTo)) : 'ingen testmottagare finns för det här kontot' ?></b>, aldrig kampanjens mottagare. Testet läggs inte i mottagarlistan.</li>
        <li>Går via <b>Amazon SES</b>. Det är samma brev som utskicket, med en avregistreringslänk som hör till testadressen. Ingen märkning läggs på ämnet.</li>
    </ul>
    <?php if (!$testSes): ?>
        <p class="utsk-bad" data-test="ses-saknas" style="color:#b00020"><?= e(flow_utskick_ses_missing_text()) ?> Testet skickas inte.</p>
    <?php endif; ?>
    <?php if ($testEmpty): ?>
        <p class="utsk-bad" data-test="tom" style="color:#b00020">Designen är tom. Bygg och spara brevet innan du skickar test.</p>
    <?php endif; ?>
    <form class="utsk-meta" method="post" action="<?= e($self) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.test">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label>Testadresser (flera skiljs med komma) <input name="test_email" type="text" maxlength="500" value="<?= e($default) ?>" autocomplete="off" spellcheck="false"></label>
        <label>Förnamn i testet <input name="test_name" type="text" maxlength="60" value="" autocomplete="off" placeholder="Anna"></label>
        <button class="btn btn-secondary" style="min-height:44px" type="submit"<?= (!$testSes || $default === '' || $testEmpty) ? ' disabled aria-disabled="true"' : '' ?>>Skicka test</button>
    </form>
</section>
<section class="utsk-panel" data-view="redo">
    <h2 class="notis-section">Redo att skicka</h2>
    <?php if (!flow_utskick_ses_configured()): ?>
        <p class="utsk-bad" data-ses-missing="1" style="color:#b00020"><?= e(flow_utskick_ses_missing_text()) ?></p>
    <?php endif; ?>
    <?php if (!$on): ?>
        <p class="notis-lead">Massutskick är av. Bara tillåtna testadresser kan få brev. En admin slår på utskick under Leverans, och varje kampanj bekräftas med ordet SKICKA.</p>
    <?php else: ?>
        <p class="notis-lead">Massutskick är på. Bekräfta den här kampanjen för att köa mottagarna. Taket är <?= (int) flow_utskick_cap() ?> adresser.</p>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.confirm">
            <input type="hidden" name="id" value="<?= $id ?>">
            <label>Skriv SKICKA <input name="confirm_word" maxlength="20" autocomplete="off"></label>
            <label class="utsk-check"><input type="checkbox" name="confirm_check" value="1"> Jag har läst mottagarna och vill köa utskicket</label>
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Bekräfta kö</button>
        </form>
    <?php endif; ?>
    <p class="utsk-row-actions">
        <a class="btn btn-secondary utsk-link" style="min-height:44px" href="<?= e($report) ?>">Rapport</a>
        <?php if ($admin && in_array($status, ['skickar', 'schemalagd'], true)): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.pause">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="btn btn-secondary" style="min-height:44px" type="submit">Pausa</button>
            </form>
        <?php endif; ?>
        <?php if ($admin && $status === 'pausad'): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.resume">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="btn btn-secondary" style="min-height:44px" type="submit">Fortsätt</button>
            </form>
        <?php endif; ?>
        <?php if ($admin && in_array($status, ['skickar', 'pausad', 'schemalagd'], true)): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.cancel">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="btn btn-secondary" style="min-height:44px" type="submit">Avbryt</button>
            </form>
        <?php endif; ?>
        <form method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.copy">
            <input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Kopiera</button>
        </form>
    </p>
</section>
    <?php
    return (string) ob_get_clean();
}

function flow_utskick_audience_panel(): string
{
    $id = (int) ($_GET['id'] ?? 0);
    $groups = [
        ['Alla kontakter', 'all', '', ''],
    ];
    foreach (flow_utskick_company_labels() as $coId => $coLabel) {
        $groups[] = [$coLabel, 'company', $coId, ''];
    }
    foreach (flow_utskick_products() as [$prodLabel, $prodKey]) {
        $groups[] = [$prodLabel, 'product', '', $prodKey];
    }
    $html = '<section class="utsk-panel" data-view="mottagare"><h2 class="notis-section">Mottagare</h2>';
    $html .= '<p class="notis-lead">Antalet är kontakter med mejl, utan spärrade adresser och utan dubbletter.</p><ul class="utsk-groups">';
    foreach ($groups as $group) {
        $spec = flow_utskick_audience_spec([
            'kind' => $group[1],
            'company' => $group[2],
            'product' => $group[3],
        ]);
        $count = flow_utskick_audience_count($spec);
        $query = 'kind=' . rawurlencode($group[1]);
        if ($group[2] !== '') {
            $query .= '&company=' . rawurlencode($group[2]);
        }
        if ($group[3] !== '') {
            $query .= '&product=' . rawurlencode($group[3]);
        }
        $html .= '<li data-aud="' . e($query) . '"><strong>' . e($group[0]) . '</strong><span data-count>' . (int) $count . ' mottagare</span></li>';
    }
    $html .= '</ul>';
    $html .= '<form class="utsk-meta" method="get" action="' . e(flow_nyhetsbrev_href_page(['vy' => 'mottagare'])) . '">';
    $html .= '<input type="hidden" name="p" value="utskick"><input type="hidden" name="flik" value="nyhetsbrev"><input type="hidden" name="vy" value="mottagare">';
    if ($id > 0) {
        $html .= '<input type="hidden" name="id" value="' . $id . '">';
    }
    $html .= '<label>Eget filter, ort eller namn <input name="aud_q" maxlength="40" value="' . e((string) ($_GET['aud_q'] ?? '')) . '"></label>';
    $html .= '<button class="btn btn-secondary" style="min-height:44px" type="submit">Räkna filter</button></form>';
    $q = trim((string) ($_GET['aud_q'] ?? ''));
    if ($q !== '') {
        $n = flow_utskick_audience_count(flow_utskick_audience_spec(['kind' => 'custom', 'q' => $q]));
        $html .= '<p class="notis-lead">' . (int) $n . ' mottagare i filtret.</p>';
    }
    $html .= '</section>';

    return $html;
}

function flow_utskick_report_html(int $id): string
{
    $report = flow_utskick_report($id);
    $labels = [
        'sent' => 'Skickade',
        'delivered' => 'Levererade',
        'bounce_hard' => 'Hård studs',
        'bounce_soft' => 'Mjuk studs',
        'unique_opens' => 'Öppnade',
        'unique_clicks' => 'Klick',
        'unsub' => 'Avregistrerade',
        'complaint' => 'Klagomål',
    ];
    $html = '<section class="utsk-panel" data-view="rapport"><h2 class="notis-section">Rapport</h2>';
    $html .= '<p class="notis-lead">Öppningar är osäkra. Apple Mail Privacy Protection kan räkna öppningar utan att brevet lästs. Klick är det primära måttet.</p>';
    if ((int) $report['sent'] === 0 && $report['tests'] === []) {
        $html .= '<p class="notis-lead">Just nu skickas inget.</p>';
    }
    $html .= '<div class="utsk-stats">';
    foreach ($labels as $key => $label) {
        $html .= '<div class="utsk-stat"><b>' . (int) ($report[$key] ?? 0) . '</b><span>' . e($label) . '</span></div>';
    }
    if ((int) $report['oklart'] > 0) {
        $html .= '<div class="utsk-stat"><b>' . (int) $report['oklart'] . '</b><span>' . e('Oklart utfall (skickas inte om)') . '</span></div>';
    }
    $html .= '</div>';
    if ($report['tests'] !== []) {
        $html .= '<h3 class="notis-section">Testsändningar</h3><ul class="utsk-groups">';
        foreach ($report['tests'] as $test) {
            if (!is_array($test)) {
                continue;
            }
            $html .= '<li><strong>' . e((string) ($test['email'] ?? '')) . '</strong><span>' . e((string) ($test['happened_at'] ?? '')) . '</span></li>';
        }
        $html .= '</ul>';
    }
    $links = $report['links'];
    if (is_array($links) && $links !== []) {
        $html .= '<h3 class="notis-section">Klick per länk</h3><ul class="utsk-groups">';
        foreach ($links as $link) {
            if (!is_array($link)) {
                continue;
            }
            $html .= '<li><strong>Länk ' . (int) ($link['link_index'] ?? 0) . '</strong><span>' . (int) ($link['n'] ?? 0) . ' unika</span></li>';
        }
        $html .= '</ul>';
    }
    if (function_exists('flow_is_admin') && flow_is_admin()) {
        $self = flow_nyhetsbrev_href_page(['vy' => 'statistik', 'id' => (string) $id]);
        $html .= '<form class="utsk-meta" method="post" action="' . e($self) . '">';
        $html .= flow_csrf_field();
        $html .= '<input type="hidden" name="action" value="utskick.export"><input type="hidden" name="id" value="' . $id . '">';
        $html .= '<label>CSV <select name="category">';
        foreach (['sent' => 'Skickade', 'bounce_hard' => 'Hård studs', 'bounce_soft' => 'Mjuk studs', 'open' => 'Öppnade', 'click' => 'Klick', 'unsubscribe' => 'Avregistrerade', 'complaint' => 'Klagomål', 'test' => 'Test'] as $value => $label) {
            $html .= '<option value="' . e($value) . '">' . e($label) . '</option>';
        }
        $html .= '</select></label><button class="btn btn-secondary" style="min-height:44px" type="submit">Exportera</button></form>';
    }
    $html .= '</section>';
    if (flow_utskick_segment_on()) {
        require_once __DIR__ . '/utskick_segment_ui.php';
        require_once __DIR__ . '/utskick_report_ui.php';
        $html .= flow_utskick_compare_html($id, $report) . flow_utskick_people_html($id, $report) . flow_utskick_followup_html($id);
    }

    return $html;
}

function flow_utskick_leverans_html(): string
{
    $on = flow_utskick_real_send_enabled();
    $admin = function_exists('flow_is_admin') && flow_is_admin();
    $self = flow_nyhetsbrev_href_page(['vy' => 'leverans']);
    $cached = flow_utskick_dns_cache_read();
    ob_start();
    ?>
<section class="utsk-panel" data-view="leverans">
    <h2 class="notis-section">Leveranskontroll</h2>
    <p class="notis-lead">DNS slås upp bara när du ber om det. Övriga sidor rör inte kontrollen.</p>
    <?php if (!flow_utskick_ses_configured()): ?>
        <p class="utsk-bad" data-ses-missing="1" style="color:#b00020"><?= e(flow_utskick_ses_missing_text()) ?></p>
    <?php endif; ?>
    <?php if ($admin): ?>
        <p class="notis-lead"><a href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'leverantor'])) ?>">Förväntade poster för leverantören</a></p>
    <?php endif; ?>
    <?php if (is_array($cached)): ?>
        <ul class="utsk-dns">
            <?php foreach ($cached as $row): ?>
                <li class="<?= !empty($row['ok']) ? 'is-ok' : 'is-bad' ?>">
                    <strong><?= e((string) $row['label']) ?></strong>
                    <span><?= !empty($row['ok']) ? 'Grön' : 'Röd' ?></span>
                    <p><?= e((string) $row['help']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="notis-lead">Ingen kontroll körd ännu.</p>
    <?php endif; ?>
    <?php if ($admin): ?>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="<?= $on ? 'utskick.gate_off' : 'utskick.gate_on' ?>">
            <button class="btn btn-secondary" style="min-height:44px" type="submit"><?= $on ? 'Stäng massutskick' : 'Slå på massutskick' ?></button>
        </form>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.cap">
            <label>Tak per kampanj <input name="cap" inputmode="numeric" value="<?= (int) flow_utskick_cap() ?>"></label>
            <button class="btn btn-primary" style="min-height:44px" type="submit">Spara tak</button>
        </form>
        <form method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.dns">
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Kolla DNS</button>
        </form>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.suppress">
            <label>Spärra adress <input name="email" type="email" maxlength="191" autocomplete="off"></label>
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Spärra</button>
        </form>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.suppress_import">
            <label for="utsk-import-list">Avregistrerade adresser (en per rad, eller komma, semikolon)</label>
            <textarea id="utsk-import-list" name="list" rows="5" style="width:100%" autocomplete="off"></textarea>
            <label for="utsk-import-file">CSV- eller textfil (högst 1 MB, sparas inte)</label>
            <input id="utsk-import-file" name="list_file" type="file" accept=".csv,.txt,text/plain,text/csv">
            <p class="notis-lead">Högst 20 000 adresser per körning. Adresser som redan är spärrade ändras inte.</p>
            <?php
            $lastImport = trim(flow_utskick_setting('utskick_suppress_import_last', ''));
            if ($lastImport !== ''):
            ?>
                <p class="notis-lead">Senaste import: <?= e($lastImport) ?></p>
            <?php endif; ?>
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Importera avregistrerade</button>
        </form>
        <form class="utsk-meta" method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.unsub_preview">
            <label>Tillåten testadress <input name="email" type="email" maxlength="191" autocomplete="off" placeholder="<?= e(str_replace('@', '+test@', flow_utskick_test_default())) ?>"></label>
            <button class="btn btn-secondary" style="min-height:44px" type="submit">Visa avregistreringslänk</button>
        </form>
        <?php
        $preview = (isset($_SESSION) && is_array($_SESSION)) ? ($_SESSION['flow_utskick_unsub_preview'] ?? null) : null;
        if (is_array($preview) && !empty($preview['ok']) && !empty($preview['url'])):
            unset($_SESSION['flow_utskick_unsub_preview']);
        ?>
            <div class="utsk-unsub-preview">
                <h3 class="notis-section">Avregistreringslänk</h3>
                <p class="notis-lead"><?= e((string) ($preview['email'] ?? '')) ?></p>
                <p>Öppna i webbläsaren:</p>
                <p><a href="<?= e((string) $preview['url']) ?>" rel="noopener noreferrer"><?= e((string) $preview['url']) ?></a></p>
                <p>One-click POST till samma adress, med kroppen <code><?= e((string) ($preview['post_body'] ?? 'List-Unsubscribe=One-Click')) ?></code>.</p>
                <p class="notis-lead"><?= e((string) ($preview['post_url'] ?? $preview['url'])) ?></p>
            </div>
        <?php endif; ?>
        <?php
        if (!function_exists('flow_utskick_suppression_rows')) {
            require_once __DIR__ . '/utskick_suppress.php';
        }
        $rows = flow_utskick_suppression_rows();
        $reasons = [
            'unsub' => 'Avregistrerad',
            'hard_bounce' => 'Hård studs',
            'complaint' => 'Klagomål',
            'manual' => 'Manuell',
        ];
        ?>
        <h3 class="notis-section">Spärrlista</h3>
        <?php
        $counts = flow_utskick_suppression_counts();
        if ($counts !== []):
            $parts = [];
            foreach ($counts as $key => $n) {
                $parts[] = ($reasons[$key] ?? $key) . ' ' . $n;
            }
        ?>
            <p class="notis-lead">Totalt <?= (int) array_sum($counts) ?> spärrar (<?= e(implode(', ', $parts)) ?>)<?= count($rows) >= 500 ? '. Listan nedan visar de 500 senaste.' : '' ?></p>
        <?php endif; ?>
        <?php if ($rows === []): ?>
            <p class="notis-lead">Inga spärrade adresser.</p>
        <?php else: ?>
            <ul class="utsk-groups utsk-suppress">
                <?php foreach ($rows as $row): ?>
                    <?php
                    $email = (string) ($row['email'] ?? '');
                    $reason = $reasons[(string) ($row['reason'] ?? '')] ?? (string) ($row['reason'] ?? '');
                    $when = (string) ($row['created_at'] ?? '');
                    ?>
                    <li>
                        <strong><?= e($email) ?></strong>
                        <span><?= e($reason) ?><?= $when !== '' ? ' · ' . e($when) : '' ?></span>
                        <form method="post" action="<?= e($self) ?>">
                            <?= flow_csrf_field() ?>
                            <input type="hidden" name="action" value="utskick.unsuppress">
                            <input type="hidden" name="email" value="<?= e($email) ?>">
                            <button class="btn btn-secondary" style="min-height:44px" type="submit" onclick="return confirm('Ta bort spärren för den här adressen?')">Ta bort spärr</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php else: ?>
        <p class="notis-lead">Bara admin ändrar utskick och DNS.</p>
    <?php endif; ?>
</section>
    <?php
    return (string) ob_get_clean();
}

function flow_utskick_pref_html(): string
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return '<section class="utsk-panel" data-view="avprenumeration"><h2 class="notis-section">Avprenumeration</h2><p class="notis-lead">Bara admin.</p></section>';
    }
    if (!function_exists('flow_mail_pref_search')) {
        require_once __DIR__ . '/mail_pref.php';
    }
    $self = flow_nyhetsbrev_href_page(['vy' => 'avprenumeration']);
    $query = trim((string) ($_GET['q'] ?? ''));
    $preview = (isset($_SESSION) && is_array($_SESSION)) ? ($_SESSION['flow_mail_pref_preview'] ?? null) : null;
    $showPreview = is_array($preview) && isset($preview['new'], $preview['already'], $preview['invalid']);
    $rows = flow_mail_pref_search($query);
    $sources = ['upload' => 'Uppladdning', 'page' => 'Sidan', 'admin' => 'Admin'];
    ob_start();
    ?>
<section class="utsk-panel" data-view="avprenumeration">
    <h2 class="notis-section">Avprenumeration</h2>
    <p class="notis-lead">Ladda upp adresser som redan sagt nej till nyhetsbrev. Mötesbekräftelser och offerter påverkas inte. Varje rad kan vara en adress, ett namn med adress inom vinkelparentes, eller en CSV-rad.</p>
    <form class="utsk-meta" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.pref_preview">
        <label>Lista <textarea name="list" rows="8" maxlength="2000000" placeholder="anna@example.test&#10;Bo &lt;bo@example.test&gt;"></textarea></label>
        <label>CSV-fil <input name="list_file" type="file" accept=".csv,.txt,text/plain,text/csv"></label>
        <label class="pref-check"><input type="checkbox" name="also_info" value="1"> <span>Ta även bort viktig information</span></label>
        <p class="notis-lead">Förvalt är bara nyhetsbrev. Viktig information är till exempel ändrade garantivillkor eller pris.</p>
        <?php if ($showPreview): ?>
        <button class="btn btn-secondary" style="min-height:44px" type="submit">Räkna</button>
        <?php else: ?>
        <button class="btn btn-primary" style="min-height:44px" type="submit">Räkna</button>
        <?php endif; ?>
    </form>
    <?php if ($showPreview): ?>
        <div class="utsk-stats" data-pref="rakning">
            <div class="utsk-stat"><b><?= (int) $preview['new'] ?></b><span>Nya</span></div>
            <div class="utsk-stat"><b><?= (int) $preview['already'] ?></b><span>Redan i listan</span></div>
            <div class="utsk-stat"><b><?= (int) $preview['invalid'] ?></b><span>Ogiltiga</span></div>
        </div>
        <form method="post" action="<?= e($self) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="utskick.pref_import">
            <button class="btn btn-primary" style="min-height:44px" type="submit">Spara avprenumerationen</button>
        </form>
    <?php endif; ?>
    <h3 class="notis-section">Listan</h3>
    <form class="utsk-meta" method="get" action="<?= e($self) ?>">
        <input type="hidden" name="p" value="utskick">
        <input type="hidden" name="flik" value="nyhetsbrev">
        <input type="hidden" name="vy" value="avprenumeration">
        <label>Sök <input name="q" value="<?= e($query) ?>" maxlength="80" autocomplete="off"></label>
        <button class="btn btn-secondary" style="min-height:44px" type="submit">Sök</button>
    </form>
    <?php if ($rows === []): ?>
        <p class="notis-lead">Inga adresser i urvalet.</p>
    <?php else: ?>
        <ul class="utsk-groups utsk-suppress">
            <?php foreach ($rows as $row): ?>
                <?php
                $email = (string) ($row['email'] ?? '');
                $bits = [];
                if ((int) ($row['opt_news'] ?? 0) === 1) {
                    $bits[] = 'Nyhetsbrev';
                }
                if ((int) ($row['opt_info'] ?? 0) === 1) {
                    $bits[] = 'Viktig information';
                }
                $source = $sources[(string) ($row['source'] ?? '')] ?? (string) ($row['source'] ?? '');
                $when = (string) ($row['updated_at'] ?? '');
                ?>
                <li>
                    <strong><?= e($email) ?></strong>
                    <span><?= e(implode(', ', $bits)) ?><?= $source !== '' ? ' · ' . e($source) : '' ?><?= $when !== '' ? ' · ' . e($when) : '' ?></span>
                    <form method="post" action="<?= e($self) ?>">
                        <?= flow_csrf_field() ?>
                        <input type="hidden" name="action" value="utskick.pref_remove">
                        <input type="hidden" name="email" value="<?= e($email) ?>">
                        <button class="btn btn-secondary" style="min-height:44px" type="submit">Ta bort</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
    <?php
    return (string) ob_get_clean();
}
