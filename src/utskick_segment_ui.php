<?php

declare(strict_types=1);

/** Utskick: vyerna för segment, mallval, uppföljning och omskick (bara kunder, tenant 2 och uppåt). Ingen SQL. CSS: assets/css/utskick-segment.css. */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_audience.php';
require_once __DIR__ . '/utskick_mallar.php';

const FLOW_UTSKICK_PREVIEW_ROWS = 50;

/** Dolda fält med villkoren. @param array<string,mixed> $seg */
function flow_utskick_segment_hidden(array $seg): string
{
    $html = '';
    foreach ($seg['rel'] as $rel) {
        $html .= '<input type="hidden" name="seg[rel][]" value="' . e($rel) . '">';
    }
    foreach (['orter' => implode(', ', $seg['orter']), 'ej_dagar' => $seg['ej_dagar'], 'eng' => $seg['eng'], 'eng_id' => $seg['eng_id']] as $key => $value) {
        $html .= '<input type="hidden" name="seg[' . $key . ']" value="' . e((string) $value) . '">';
    }

    return $html;
}

/** @param array<string,mixed> $seg */
function flow_utskick_segment_href(array $seg, int $campaignId): string
{
    return flow_nyhetsbrev_href_page(['vy' => 'mottagare', 'id' => $campaignId > 0 ? (string) $campaignId : ''])
        . '&' . http_build_query(['kind' => 'segment', 'seg' => ['orter' => implode(', ', $seg['orter'])] + $seg]);
}

function flow_utskick_segment_panel(): string
{
    $id = (int) ($_GET['id'] ?? 0);
    $campaign = $id > 0 ? flow_nyhetsbrev_campaign($id) : null;
    $id = $campaign === null ? 0 : $id;
    $picked = ($_GET['kind'] ?? '') === 'segment';
    $spec = $picked || $campaign === null
        ? flow_utskick_audience_spec(['kind' => 'segment', 'seg' => $_GET['seg'] ?? null])
        : flow_utskick_audience_from_campaign($campaign);
    $seg = $spec['seg'] ?? flow_utskick_segment_norm([]);
    $empty = flow_utskick_segment_is_empty($seg);
    $spec = flow_utskick_audience_spec(['kind' => 'segment', 'seg' => $seg]) + ['campaign_id' => $id];
    $count = $empty ? 0 : flow_utskick_audience_count($spec);
    $campaigns = flow_utskick_segment_campaigns();
    $self = flow_nyhetsbrev_href_page(['vy' => 'mottagare', 'id' => $id > 0 ? (string) $id : '']);
    ob_start();
    ?>
<?php if ($campaign !== null): ?>
<p class="utsk-back"><a href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id])) ?>">Till kampanjen <?= e((string) $campaign['name']) ?></a></p>
<?php endif; ?>
<section class="utsk-panel utsk-seg" data-view="segment">
    <form method="get" action="<?= e(flow_url('index.php')) ?>" data-seg-form>
        <input type="hidden" name="p" value="utskick"><input type="hidden" name="flik" value="nyhetsbrev"><input type="hidden" name="vy" value="mottagare">
        <input type="hidden" name="kind" value="segment">
        <?php if ($id > 0): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>
        <header class="utsk-seg-head">
            <div>
                <h2 class="notis-section">Vem ska få brevet?</h2>
                <p class="notis-lead">Kontakten ska uppfylla alla villkor du väljer. Spärrade och avregistrerade räknas bort.</p>
            </div>
            <p class="utsk-seg-count" role="status" aria-live="polite"><b data-seg-count><?= $count ?></b> <span>mottagare</span></p>
        </header>
        <fieldset class="utsk-seg-rel">
            <legend>Relation</legend>
            <?php foreach (CRM_RELATIONS as $key => $label): ?>
            <label class="utsk-seg-chip"><input type="checkbox" name="seg[rel][]" value="<?= e($key) ?>"<?= in_array($key, $seg['rel'], true) ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="utsk-seg-grid">
            <label>Orter <input name="seg[orter]" maxlength="600" value="<?= e(implode(', ', $seg['orter'])) ?>" placeholder="Filial, Lund" autocomplete="off"></label>
            <label>Inte fått utskick de senaste
                <select name="seg[ej_dagar]">
                    <option value="0">Spelar ingen roll</option>
                    <?php foreach (FLOW_UTSKICK_SEGMENT_DAYS as $days): ?>
                    <option value="<?= $days ?>"<?= $seg['ej_dagar'] === $days ? ' selected' : '' ?>><?= $days ?> dagarna</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Tidigare intresse
                <select name="seg[eng]">
                    <option value="">Spelar ingen roll</option>
                    <?php foreach (FLOW_UTSKICK_SEGMENT_ENG as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $seg['eng'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>I utskicket
                <select name="seg[eng_id]">
                    <option value="0">Något tidigare utskick</option>
                    <?php foreach ($campaigns as $cid => $name): ?>
                    <option value="<?= $cid ?>"<?= $seg['eng_id'] === $cid ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <p class="notis-lead">Öppningar är osäkra, eftersom vissa mejlprogram öppnar brev automatiskt. Klick är säkrare.</p>
        <button class="btn btn-primary" type="submit">Visa mottagare</button>
    </form>
    <?php if ($picked && $empty): ?>
    <p class="notis-empty" data-seg-result>Välj minst ett villkor.</p>
    <?php elseif (!$empty): ?>
    <div class="utsk-seg-result" data-seg-result>
        <h3><?= e(flow_utskick_segment_text($seg, $campaigns)) ?></h3>
        <?= flow_utskick_segment_people($spec, $count) ?>
        <div class="utsk-seg-actions">
            <?php if ($campaign !== null): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.segment_use"><input type="hidden" name="id" value="<?= $id ?>">
                <?= flow_utskick_segment_hidden($seg) ?>
                <button class="btn btn-primary" type="submit">Använd i kampanjen</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.segment_save"><input type="hidden" name="id" value="<?= $id ?>">
                <?= flow_utskick_segment_hidden($seg) ?>
                <label>Spara segmentet som <input name="segment_name" maxlength="80" required autocomplete="off" placeholder="Kunder i Filial"></label>
                <button class="btn btn-secondary" type="submit">Spara</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
</section>
    <?= flow_utskick_segment_saved_html($id, $self, $campaigns) ?>
    <?php

    return (string) ob_get_clean();
}

/** De första mottagarna, för granskning. @param array<string,mixed> $spec */
function flow_utskick_segment_people(array $spec, int $count): string
{
    if ($count === 0) {
        return '<p class="notis-lead">Ingen kontakt passar in just nu.</p>';
    }
    $people = flow_utskick_audience_preview($spec, FLOW_UTSKICK_PREVIEW_ROWS);
    if ($people === []) {
        return '<p class="notis-lead">Du har inte behörighet att se mottagarna.</p>';
    }
    $html = '<details class="utsk-seg-people"><summary>Granska mottagarna</summary><ul>';
    foreach ($people as $person) {
        $html .= '<li><a href="' . e(flow_utskick_contact_href($person['contact_id'])) . '">' . e($person['name'] !== '' ? $person['name'] : $person['email']) . '</a><span>' . e($person['email']) . '</span></li>';
    }
    $html .= '</ul>';
    if ($count > count($people)) {
        $html .= '<p class="notis-lead">Visar ' . count($people) . ' av ' . $count . '.</p>';
    }

    return $html . '</details>';
}

function flow_utskick_contact_href(string $contactId): string
{
    return flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $contactId]));
}

/** @param array<int,string> $campaigns */
function flow_utskick_segment_saved_html(int $campaignId, string $self, array $campaigns): string
{
    $html = '<section class="utsk-panel" data-view="sparade-segment"><h2 class="notis-section">Sparade segment</h2>';
    $saved = flow_utskick_segment_list();
    if ($saved === []) {
        return $html . '<p class="notis-lead">Inga än. Välj villkor ovan och spara urvalet, så finns det kvar till nästa utskick.</p></section>';
    }
    $html .= '<ul class="utsk-seg-saved">';
    foreach ($saved as $one) {
        $html .= '<li><a href="' . e(flow_utskick_segment_href($one['seg'], $campaignId)) . '"><strong>' . e($one['name']) . '</strong><span>' . e(flow_utskick_segment_text($one['seg'], $campaigns)) . '</span></a>'
            . '<form method="post" action="' . e($self) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="utskick.segment_archive"><input type="hidden" name="id" value="' . $campaignId . '"><input type="hidden" name="segment_id" value="' . $one['id'] . '">'
            . '<button class="btn btn-secondary" type="submit">Arkivera</button></form></li>';
    }

    return $html . '</ul></section>';
}

/** Segmentvalet i kampanjens formulär. @param array<string,mixed> $row */
function flow_utskick_segment_select(array $row): string
{
    $id = (int) $row['id'];
    $current = flow_utskick_audience_from_campaign($row)['seg'] ?? null;
    $html = '<label>Segment <select name="aud_segment"><option value="0">'
        . e($current === null ? '—' : 'Nuvarande: ' . flow_utskick_segment_text($current, flow_utskick_segment_campaigns())) . '</option>';
    foreach (flow_utskick_segment_list() as $one) {
        $html .= '<option value="' . $one['id'] . '">' . e($one['name']) . '</option>';
    }

    return $html . '</select></label><p class="notis-lead">Välj Segment under Mottagare för att använda det. <a href="'
        . e(flow_nyhetsbrev_href_page(['vy' => 'mottagare', 'id' => (string) $id])) . '">Bygg ett segment och se antalet</a></p>';
}

/** Ny kampanj: välj mall, namn och ämne. */
function flow_utskick_create_html(): string
{
    ob_start();
    ?>
<section class="utsk-panel" data-view="kampanjer">
    <h2 class="notis-section">Ny kampanj</h2>
    <p class="notis-lead">Välj en mall att börja från. Kampanjen blir ett utkast och inget skickas.</p>
    <form class="utsk-create" method="post" action="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>" data-create="mall">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="nyhetsbrev.create">
        <input type="hidden" name="editor" value="design">
        <fieldset class="utsk-tpl">
            <legend>Mall</legend>
            <?php $first = true; foreach (flow_utskick_ready_templates() as $key => $tpl): ?>
            <label class="utsk-tpl-card">
                <input type="radio" name="mall" value="<?= e($key) ?>"<?= $first ? ' checked' : '' ?>>
                <span class="utsk-tpl-shot" aria-hidden="true"><iframe sandbox="" tabindex="-1" loading="lazy" title="" srcdoc="<?= e('<body style="margin:0">' . str_replace('{{fornamn}}', 'Anna', $tpl['design_html'])) ?>"></iframe></span>
                <span class="utsk-tpl-text"><b><?= e($tpl['name']) ?></b><small><?= e($tpl['desc']) ?></small></span>
            </label>
            <?php $first = false; endforeach; ?>
        </fieldset>
        <?php $own = flow_utskick_template_list(); if ($own !== []): ?>
        <fieldset class="utsk-tpl-own">
            <legend>Egna mallar</legend>
            <?php foreach ($own as $tpl): ?>
            <label class="utsk-seg-chip"><input type="radio" name="mall" value="<?= $tpl['id'] ?>"><span><?= e($tpl['name']) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>
        <div class="utsk-seg-grid">
            <label>Namn <input name="name" maxlength="120" required autocomplete="off" placeholder="Syns bara för er"></label>
            <label>Ämne <input name="subject" maxlength="180" autocomplete="off" placeholder="Syns i inkorgen"></label>
        </div>
        <button class="btn btn-primary" type="submit">Skapa kampanj</button>
    </form>
</section>
    <?php

    return (string) ob_get_clean();
}

/** De färdiga mallarna på editorsidan. */
function flow_utskick_ready_list_html(int $id, string $self): string
{
    $html = '<h3 class="notis-section">Färdiga mallar</h3><ul class="utsk-design-tpl-list">';
    foreach (flow_utskick_ready_templates() as $key => $tpl) {
        $html .= '<li><strong>' . e($tpl['name']) . '</strong><form method="post" data-fetch="1" action="' . e($self) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="nyhetsbrev.template_use"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="template_id" value="' . e($key) . '">'
            . '<label class="utsk-check"><input type="checkbox" name="replace_ok" value="1"> Ersätt nuvarande design (osparat försvinner)</label>'
            . '<button class="btn btn-secondary" type="submit" disabled data-needs-editor="1">Använd mall</button></form></li>';
    }

    return $html . '</ul>';
}

/** Rapportens uppföljning: klickare som förslag, och nytt utkast till dem som inte öppnat. */
function flow_utskick_followup_html(int $id): string
{
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return '';
    }
    $self = flow_nyhetsbrev_href_page(['vy' => 'statistik', 'id' => (string) $id]);
    require_once __DIR__ . '/dashboard.php';
    $tasks = flow_dashboard_att_gora_on();
    $clickers = flow_utskick_report_clickers($id);
    ob_start();
    ?>
<section class="utsk-panel" data-view="uppfoljning">
    <h2 class="notis-section">Förslag att följa upp</h2>
    <?php if ($clickers === []): ?>
    <p class="notis-lead">Inga klick att följa upp. De som klickar och som du har behörighet till visas här.</p>
    <?php else: ?>
    <p class="notis-lead">De här klickade i brevet. Du väljer själv vilka du hör av dig till. Inget skickas härifrån.</p>
    <ul class="utsk-seg-saved">
        <?php foreach ($clickers as $c): ?>
        <li>
            <?php if ($c['contact_id'] !== ''): ?>
            <a href="<?= e(flow_utskick_contact_href($c['contact_id'])) ?>"><strong><?= e($c['name']) ?></strong><span><?= $c['clicks'] ?> klick</span></a>
            <?php else: ?>
            <p><strong><?= e($c['name']) ?></strong><span><?= $c['clicks'] ?> klick</span></p>
            <?php endif; ?>
            <?php if ($tasks): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="utskick.followup"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="recipient_id" value="<?= $c['id'] ?>">
                <button class="btn btn-secondary" type="submit">Lägg i Att göra</button>
            </form>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
<?php if ((string) $row['status'] === 'skickad'): ?>
<?php $left = flow_utskick_audience_count(['kind' => 'segment', 'seg' => ['eng' => 'not_opened', 'eng_id' => $id]]); ?>
<section class="utsk-panel" data-view="skicka-igen">
    <h2 class="notis-section">Skicka igen till icke-öppnare</h2>
    <?php if ($left === 0): ?>
    <p class="notis-lead">Alla som kan få brevet har öppnat det.</p>
    <?php else: ?>
    <p class="notis-lead"><?= $left ?> mottagare har inte öppnat brevet. Du får ett nytt utkast där du kan byta ämne. Det skickas först när du bekräftar det med SKICKA.</p>
    <form class="utsk-seg-actions" method="post" action="<?= e($self) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="utskick.resend"><input type="hidden" name="id" value="<?= $id ?>">
        <label class="utsk-check"><input type="checkbox" name="confirm_check" value="1" required> Jag vill skriva till dem en gång till</label>
        <button class="btn btn-secondary" type="submit">Skapa utkast</button>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>
    <?php

    return (string) ob_get_clean();
}
