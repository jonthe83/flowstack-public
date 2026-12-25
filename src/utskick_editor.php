<?php

declare(strict_types=1);

/**
 * Nyhetsbrev: den visuella editorn (vy=designa) och dess actions (design_save, template_*).
 *
 * Fas 4a. Lagring, sanering och mallar kommer från utskick_design.php. Här finns bara sidan och actionlagret.
 * Allt är bundet till aktuell kund (flow_nyhetsbrev_campaign, flow_utskick_template_* använder flow_tenant_param).
 * design_json läggs i sidan som DATA (<script type="application/json">), aldrig som markup.
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_design.php';

/** Felrad till flash: läsbar svenska, högst 160 tecken och utan tecken som flashfiltret nekar. */
function flow_utskick_editor_flash(string $text): string
{
    $text = trim((string) preg_replace('/[<>@\x00-\x1f\x7f]+/u', ' ', $text));
    $text = 'Utskick. ' . $text;

    return mb_strlen($text) > 160 ? mb_substr($text, 0, 159) . '…' : $text;
}

/** Är kampanjen en visuell kampanj (editor = design), även innan första sparningen? */
function flow_utskick_editor_is_visual(?array $row): bool
{
    return is_array($row) && (string) ($row['editor'] ?? 'block') === 'design';
}

/**
 * @param array<string, mixed> $post
 */
function flow_utskick_editor_action(string $action, array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    $GLOBALS['_FLOW_NEWS_ID'] = $id;
    $GLOBALS['_FLOW_NEWS_VY'] = 'designa';
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return flow_utskick_editor_flash('Kampanjen finns inte.');
    }
    if (!flow_utskick_editor_is_visual($row)) {
        return flow_utskick_editor_flash('Kampanjen använder blockeditorn.');
    }
    if ($action === 'nyhetsbrev.design_save') {
        // Explicit kontroll i action-lagret (flow_utskick_design_save kontrollerar den också): låst eller bekräftad kampanj skrivs aldrig över.
        if (!flow_utskick_design_editable($row)) {
            return flow_utskick_editor_flash('Kampanjen är låst och kan inte ändras.');
        }
        $json = (string) ($post['design_json'] ?? '');
        $html = (string) ($post['html'] ?? '');
        // En editor som inte hunnit starta (eller ett handgjort anrop) postar tomma fält: det får aldrig tömma en sparad design.
        if (trim($html) === '' || trim($json) === '') {
            return flow_utskick_editor_flash('Designen är tom. Inget sparades. Ladda om sidan och försök igen.');
        }
        if (strlen($json) > FLOW_UTSKICK_DESIGN_MAX_JSON) {
            return flow_utskick_editor_flash('Designfilen är för stor (högst 1,5 MB). Ta bort innehåll och spara igen.');
        }
        // Rå html från webbläsaren kan vara upp till 4 gånger större än den sanerade (utskrivna förkortningar). Den sanerade utdatan får
        // högst FLOW_UTSKICK_DESIGN_MAX_HTML; det avgör flow_utskick_design_save.
        if (strlen($html) > FLOW_UTSKICK_DESIGN_MAX_HTML * 4) {
            return flow_utskick_editor_flash('Designen är för stor. Ta bort innehåll och spara igen.');
        }
        try {
            $res = flow_utskick_design_save($id, $json, $html);
        } catch (Throwable) {
            return flow_utskick_editor_flash('Designen kunde inte sparas.');
        }

        return $res['ok'] ? 'Utskick. Designen är sparad.' : flow_utskick_editor_flash($res['error']);
    }
    if ($action === 'nyhetsbrev.template_use') {
        if (!flow_utskick_design_editable($row)) {
            return flow_utskick_editor_flash('Kampanjen är låst och kan inte ändras.');
        }
        if (flow_tenant_param() > 1) {
            require_once __DIR__ . '/utskick_mallar.php';
            $tpl = flow_utskick_template_pick((string) ($post['template_id'] ?? ''));
        } else {
            $tpl = flow_utskick_template_get((int) ($post['template_id'] ?? 0));
        }
        if ($tpl === null) {
            return flow_utskick_editor_flash('Mallen finns inte.');
        }
        // Ersätter bara när användaren bekräftat. En kampanj utan sparad design behöver ingen bekräftelse.
        $load = flow_utskick_design_load($id);
        $has = $load !== null && trim($load['design_html']) !== '';
        if ($has && (string) ($post['replace_ok'] ?? '') !== '1') {
            return flow_utskick_editor_flash('Bekräfta att mallen ersätter nuvarande design.');
        }
        $res = flow_utskick_design_save($id, $tpl['design_json'], $tpl['design_html']);

        return $res['ok'] ? 'Utskick. Mallen är inläst.' : flow_utskick_editor_flash($res['error']);
    }
    // Medvetet: template_save och template_archive rör bara kundens mallar, inte kampanjen. De fungerar därför
    // även när kampanjen är låst (man kan spara ett utskickat brev som mall). Kampanjen måste ändå vara kundens egen och visuell.
    if ($action === 'nyhetsbrev.template_save') {
        $res = flow_utskick_template_save((string) ($post['template_name'] ?? ''), (string) ($post['design_json'] ?? ''), (string) ($post['html'] ?? ''));

        return $res['ok'] ? 'Utskick. Mallen är sparad.' : flow_utskick_editor_flash($res['error']);
    }
    if ($action === 'nyhetsbrev.template_archive') {
        return flow_utskick_template_archive((int) ($post['template_id'] ?? 0))
            ? 'Utskick. Mallen är arkiverad.'
            : flow_utskick_editor_flash('Mallen finns inte.');
    }

    return flow_utskick_editor_flash('Okänd åtgärd.');
}

/** JSON för <script type="application/json">: inga tecken som kan avsluta eller öppna markup. */
function flow_utskick_editor_json(mixed $data): string
{
    $out = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);

    return is_string($out) ? $out : '{}';
}

/** Färgval: neutral palett. Kundens märke har bara namn och logotyp, ingen färg (flow_brand_*). */
function flow_utskick_editor_palette(): array
{
    return ['#111111', '#444444', '#888888', '#ffffff', '#1f4d3a', '#0b5cad', '#b3261e', '#c77700'];
}

function flow_utskick_editor_html(int $id): string
{
    $self = flow_nyhetsbrev_href_page(['vy' => 'designa', 'id' => (string) $id]);
    $back = flow_nyhetsbrev_href_page(['vy' => 'kampanjer']);
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return '<p class="notis-empty">Kampanjen finns inte. <a href="' . e($back) . '">Till kampanjerna</a></p>';
    }
    $meta = flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id]);
    if (!flow_utskick_editor_is_visual($row)) {
        return '<p class="utsk-back"><a href="' . e($meta) . '">Till kampanjen</a></p>'
            . '<p class="notis-empty">Den här kampanjen är byggd med block och öppnas inte i den visuella editorn.</p>';
    }
    $editable = flow_utskick_design_editable($row);
    // Startmallarna installeras bara när en redigerbar visuell kampanj öppnas med GET (aldrig för låsta kampanjer eller andra vyer).
    // Funktionen räknar alla kundens mallar inklusive arkiverade och tar ett lås per kund, så den är idempotent:
    // en arkiverad startmall kommer inte tillbaka och samtidiga första besök ger inte dubletter.
    // Kunder (tenant 2 och uppåt) har i stället de färdiga mallarna i koden (src/utskick_mallar.php).
    if ($editable && flow_tenant_param() === 1 && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
        try {
            flow_utskick_template_install_seeds();
        } catch (Throwable) {
            // Mallväljaren blir tom. Editorn fungerar ändå.
        }
    }
    $load = flow_utskick_design_load($id) ?? ['editor' => 'design', 'design_json' => '', 'design_html' => ''];
    // Servern är enda porten även vid läsning: en rad som lagts in direkt (eller före skärpta regler) når aldrig editorn.
    // Vid fel visas felet, inget laddas och Spara förblir inaktiv.
    $designError = '';
    if (trim($load['design_json']) !== '') {
        $designError = flow_utskick_design_json_error($load['design_json']);
        if ($designError !== '') {
            $load['design_json'] = '';
            $load['design_html'] = '';
        }
    }
    $templates = flow_utskick_template_list();
    $data = [
        'readonly' => !$editable,
        'design_json' => $load['design_json'],
        'design_html' => $load['design_html'],
        'design_error' => $designError,
        'max_html' => FLOW_UTSKICK_DESIGN_MAX_HTML,
        'max_json' => FLOW_UTSKICK_DESIGN_MAX_JSON,
        'palette' => flow_utskick_editor_palette(),
        'css_props' => FLOW_UTSKICK_DESIGN_CSS_PROPS,
    ];
    $asset = static fn (string $p): string => e(function_exists('flow_asset_url') ? flow_asset_url($p) : $p);
    $csrf = flow_csrf_field();
    ob_start();
    ?>
<p class="utsk-back"><a href="<?= e($back) ?>">Till kampanjerna</a></p>
<section class="utsk-design" data-view="designa" data-readonly="<?= $editable ? '0' : '1' ?>">
    <link rel="stylesheet" href="<?= $asset('assets/vendor/grapesjs/grapes.min.css') ?>">
    <link rel="stylesheet" href="<?= $asset('assets/css/utskick-design.css') ?>">
    <header class="utsk-design-head">
        <h2 class="notis-section"><?= e((string) ($row['name'] ?? '')) ?></h2>
        <p class="notis-lead">Ämne: <?= e((string) ($row['subject'] ?? '') !== '' ? (string) $row['subject'] : 'inget ämne') ?>
            · Förtext: <?= e((string) ($row['preheader'] ?? '') !== '' ? (string) $row['preheader'] : 'ingen') ?>
            · <a href="<?= e($meta) ?>">Ändra namn, ämne, förtext, mottagare och tid</a></p>
        <p class="notis-lead" data-design="sidfot">Sidfot och avregistrering läggs på automatiskt.</p>
        <?php if (!$editable): ?>
            <p class="utsk-design-lock" data-design="last" role="status">Kampanjen är låst (bekräftad eller utskickad) och kan inte ändras. Designen visas bara.</p>
        <?php endif; ?>
    </header>
    <div class="utsk-design-bar">
        <div class="utsk-design-devices" role="group" aria-label="Förhandsgranskning av storlek">
            <button class="btn btn-secondary" type="button" data-design-device="desktop" aria-pressed="true">Dator</button>
            <button class="btn btn-secondary" type="button" data-design-device="mobile" aria-pressed="false">Mobil</button>
        </div>
        <?php if ($editable): ?>
        <div class="utsk-design-colors" data-design-colors aria-label="Färger"></div>
        <form id="utsk-design-form" class="utsk-design-save" data-fetch="1" method="post" action="<?= e($self) ?>">
            <?= $csrf ?>
            <input type="hidden" name="action" value="nyhetsbrev.design_save">
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <input type="hidden" name="design_json" value="">
            <input type="hidden" name="html" value="">
            <button class="btn btn-primary" type="submit" style="min-height:44px" disabled data-needs-editor="1">Spara design</button>
        </form>
        <?php endif; ?>
    </div>
    <p class="notis-lead utsk-design-narrow" data-design="smal">Editorn är avsedd för dator. På en smal skärm går det att läsa och spara, men det är svårt att dra block.</p>
    <p class="notis-lead" data-design="hjalp">Obs: kolumner staplas inte under varandra i mottagarens e-postklient, så håll dem korta. Bilder läggs in som https-adress, ingen fil laddas upp.</p>
    <p class="notis-lead utsk-design-status" data-design="status" role="status" hidden></p>
    <p class="notis-lead utsk-design-error" data-design="fel" role="alert" hidden></p>
    <div class="utsk-design-wrap"><div id="gjs" class="utsk-design-canvas"></div></div>
    <noscript><p class="notis-empty">Editorn kräver JavaScript.</p></noscript>
    <?php if ($editable): ?>
    <div class="utsk-design-templates" data-design="mallar">
        <?php if (flow_tenant_param() > 1) {
            require_once __DIR__ . '/utskick_segment_ui.php';
            echo flow_utskick_ready_list_html($id, $self);
        } ?>
        <h3 class="notis-section"><?= flow_tenant_param() > 1 ? 'Egna mallar' : 'Mallar' ?></h3>
        <?php if ($templates === []): ?>
            <p class="notis-lead">Inga mallar än.</p>
        <?php else: ?>
        <ul class="utsk-design-tpl-list">
            <?php foreach ($templates as $tpl): ?>
            <li>
                <strong><?= e($tpl['name']) ?></strong>
                <form method="post" data-fetch="1" action="<?= e($self) ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="nyhetsbrev.template_use">
                    <input type="hidden" name="id" value="<?= (int) $id ?>">
                    <input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>">
                    <label class="utsk-check"><input type="checkbox" name="replace_ok" value="1"> Ersätt nuvarande design (osparat försvinner)</label>
                    <button class="btn btn-secondary" type="submit" style="min-height:44px" disabled data-needs-editor="1">Använd mall</button>
                </form>
                <form method="post" data-fetch="1" action="<?= e($self) ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="nyhetsbrev.template_archive">
                    <input type="hidden" name="id" value="<?= (int) $id ?>">
                    <input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>">
                    <button class="btn btn-secondary" type="submit" style="min-height:44px">Arkivera</button>
                </form>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <form id="utsk-template-form" data-fetch="1" method="post" action="<?= e($self) ?>">
            <?= $csrf ?>
            <input type="hidden" name="action" value="nyhetsbrev.template_save">
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <input type="hidden" name="design_json" value="">
            <input type="hidden" name="html" value="">
            <label>Spara nuvarande design som mall <input name="template_name" maxlength="120" required autocomplete="off" placeholder="Mallens namn"></label>
            <button class="btn btn-secondary" type="submit" style="min-height:44px" disabled data-needs-editor="1">Spara som mall</button>
        </form>
    </div>
    <?php endif; ?>
    <script type="application/json" id="utsk-design-data"><?= flow_utskick_editor_json($data) ?></script>
    <script src="<?= $asset('assets/vendor/grapesjs/grapes.min.js') ?>" defer></script>
    <script src="<?= $asset('assets/vendor/grapesjs/preset-newsletter.js') ?>" defer></script>
    <script src="<?= $asset('assets/js/utskick-design.js') ?>" defer></script>
</section>
    <?php

    return (string) ob_get_clean();
}

/** Panelen som ersätter blockeditorn på redigera-vyn för en visuell kampanj. Resten av vyn (test, bekräfta, schemalägg, rapport) är gemensam. */
function flow_utskick_editor_visual_panel(int $id): string
{
    return '<div class="utsk-editor-visual" data-visual="1"><p class="notis-lead">Innehållet byggs i den visuella editorn.</p>'
        . '<a class="btn btn-primary utsk-link" style="min-height:44px" href="' . e(flow_nyhetsbrev_href_page(['vy' => 'designa', 'id' => (string) $id])) . '">Öppna visuell editor</a></div>';
}

// ---- Förhandsvisning av designade brev (fas 4b) ---------------------------------------------------------------

/** Brevstorlek (byte) där varningen om Gmails klippgräns (ca 102 kB) visas. Hård gräns i renderaren: FLOW_UTSKICK_DESIGN_MAX_RENDERED. */
const FLOW_UTSKICK_PREVIEW_WARN_BYTES = 80000;

/**
 * Det som skulle skickas till en exempelmottagare, byggt av SAMMA renderare som utskicket (flow_utskick_message).
 * Inget skickas: transporten är en stubb som aldrig lämnar processen, mottagaren är en påhittad adress och alla
 * spårnings- och avregistreringsadresser byts mot ett ankare, så ingen giltig token för någon adress hamnar i sidan.
 *
 * @param array<string, mixed> $row
 * @return array{ok:bool, error:string, subject:string, from:string, html:string, bytes:int, warn:string}
 */
function flow_utskick_preview_message(array $row): array
{
    $fail = static fn (string $why): array => ['ok' => false, 'error' => $why, 'subject' => '', 'from' => '', 'html' => '', 'bytes' => 0, 'warn' => ''];
    $id = (int) ($row['id'] ?? 0);
    $load = flow_utskick_design_load($id);
    $designHtml = $load !== null ? trim($load['design_html']) : '';
    if ($designHtml === '') {
        return $fail('Designen är tom. Öppna den visuella editorn och bygg brevet först.');
    }
    try {
        $walk = flow_utskick_design_walk($designHtml, null);
    } catch (Throwable) {
        $walk = ['ok' => false, 'links' => []];
    }
    if (!$walk['ok']) {
        return $fail('Designen är skadad och går inte att visa. Öppna den i editorn och spara den på nytt.');
    }
    require_once __DIR__ . '/utskick_render.php';
    require_once __DIR__ . '/mail_transport/stub.php';
    $campaign = $row;
    $campaign['editor'] = 'design';
    $campaign['design_html'] = $designHtml;
    try {
        $message = flow_utskick_message($campaign, ['id' => 0, 'email' => 'anna@forhandsvisning.example', 'first_name' => 'Anna'], [], $walk['links'], new FlowStubTransport());
    } catch (FlowUtskickDesignException $e) {
        return $fail(match ($e->why) {
            'for_stor' => 'Brevet blir för stort (över ca 95 kB) och skulle klippas i Gmail. Korta ner det.',
            'avreg_saknas' => 'Avregistreringslänken kunde inte skapas, så brevet kan inte visas. Inget skickas.',
            default => 'Designen går inte att rendera. Öppna den i editorn och spara den på nytt.',
        });
    } catch (Throwable) {
        return $fail('Förhandsvisningen kunde inte skapas.');
    }
    $bytes = strlen($message->html);
    $url = '#[^"\'\s<>]*/utskick/(?:avreg|klick|preferens)\.php\?t=[^"\'\s<>]*#i';
    $html = (string) preg_replace($url, '#forhandsvisning', $message->html);
    $html = (string) preg_replace('#<img[^>]*/utskick/pixel\.php[^>]*>#i', '', $html);
    if (preg_match('#/utskick/(?:avreg|klick|preferens|pixel)\.php#i', $html) === 1) {
        return $fail('Förhandsvisningen kunde inte göras säker och visas inte.'); // Fail-closed: ingen token i sidan.
    }
    $warn = '';
    if ($bytes >= FLOW_UTSKICK_PREVIEW_WARN_BYTES) {
        $warn = 'Brevet är ' . number_format($bytes / 1000, 1, ',', '') . ' kB. Gmail klipper brev över ca 102 kB och döljer då avregistreringen. Korta ner brevet.';
    }
    $precheck = flow_utskick_design_precheck($designHtml);
    if ($precheck !== '') {
        $warn = trim($warn . ' ' . $precheck);
    }
    $from = trim($message->fromName) !== '' ? $message->fromName . ' <' . $message->fromEmail . '>' : $message->fromEmail;

    return ['ok' => true, 'error' => '', 'subject' => $message->subject, 'from' => $from, 'html' => $html, 'bytes' => $bytes, 'warn' => $warn];
}

/**
 * Förhandsvisningssidan för en visuell kampanj. Brevet ligger i en sandboxad iframe (srcdoc, sandbox utan några tillstånd:
 * inga skript, inga formulär, ingen same-origin), så inget i brevet kan köras eller nå sidan.
 *
 * @param array<string, mixed> $row
 */
function flow_utskick_preview_design_html(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $mobile = (string) ($_GET['yta'] ?? '') === 'mobil';
    $desk = flow_nyhetsbrev_href_page(['vy' => 'forhandsgranska', 'id' => (string) $id]);
    $phone = flow_nyhetsbrev_href_page(['vy' => 'forhandsgranska', 'id' => (string) $id, 'yta' => 'mobil']);
    $back = flow_nyhetsbrev_href_page(['vy' => 'designa', 'id' => (string) $id]);
    $msg = flow_utskick_preview_message($row);
    $width = $mobile ? 390 : 640;
    ob_start();
    ?>
<p class="utsk-back"><a href="<?= e($back) ?>">Tillbaka till editorn</a></p>
<p class="notis-lead">Så här ser brevet ut för mottagaren. Det är byggt av samma kod som utskicket. Ingenting skickas. {{fornamn}} visas som Anna. Länkarna i förhandsvisningen går ingenstans.</p>
<?php if (!$msg['ok']): ?>
<p class="notis-empty" data-preview="fel" role="alert"><?= e($msg['error']) ?></p>
<?php else: ?>
<p class="utsk-sub">
    <a class="chip<?= $mobile ? '' : ' chip-primary is-on' ?>" href="<?= e($desk) ?>">Dator</a>
    <a class="chip<?= $mobile ? ' chip-primary is-on' : '' ?>" href="<?= e($phone) ?>">Mobil</a>
</p>
<dl class="utsk-preview-meta" data-preview="meta">
    <dt>Ämne</dt><dd><?= e($msg['subject'] !== '' ? $msg['subject'] : 'Inget ämne') ?></dd>
    <dt>Förtext</dt><dd><?= e(trim((string) ($row['preheader'] ?? '')) !== '' ? flow_utskick_merge_text((string) $row['preheader'], 'Anna') : 'Ingen förtext') ?></dd>
    <dt>Avsändare</dt><dd><?= e($msg['from']) ?></dd>
    <dt>Storlek</dt><dd><?= e(number_format($msg['bytes'] / 1000, 1, ',', '')) ?> kB</dd>
</dl>
<?php if ($msg['warn'] !== ''): ?>
<p class="utsk-bad" data-preview="storlek" role="status" style="color:#b00020"><?= e($msg['warn']) ?></p>
<?php endif; ?>
<article class="utsk-sheet<?= $mobile ? ' is-mobile' : '' ?>" data-view="<?= $mobile ? 'preview-mobile' : 'preview' ?>" style="max-width:<?= (int) $width + 44 ?>px">
    <iframe class="utsk-preview-frame" data-preview="ram" title="Förhandsvisning av brevet" sandbox="" referrerpolicy="no-referrer"
        style="width:<?= (int) $width ?>px;max-width:100%;height:720px;box-sizing:border-box;border:1px solid #ddd;background:#fff"
        srcdoc="<?= e($msg['html']) ?>"></iframe>
</article>
<p class="notis-lead">Bilder med extern adress kan saknas här eftersom sidan inte får hämta dem. De visas i mottagarens mejl.</p>
<?php endif; ?>
    <?php

    return (string) ob_get_clean();
}

// ---- Enkelriktad omvandling block -> visuell editor (fas 4b) ---------------------------------------------------

/**
 * Bygger designens e-post-HTML ur blockraderna. Samma regler som blockrenderaren (flow_utskick_html): ogiltig bild
 * (inte https) och ogiltig knapp hoppas över men räknas, {{fornamn}} lämnas orört (renderaren byter det vid utskick).
 * Okänd blocktyp ger unknown > 0 och ingen HTML används (omvandlingen avbryts). Avdelare är en egen, uttrycklig typ.
 *
 * @param list<array<string, mixed>> $blocks
 * @return array{html:string, links:list<string>, images:int, skipped:int, unknown:int}
 */
function flow_utskick_blocks_to_design_html(array $blocks): array
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $font = 'font-family:Arial,Helvetica,sans-serif;';
    $rows = '';
    $links = [];
    $images = 0;
    $skipped = 0;
    $unknown = 0;
    foreach ($blocks as $block) {
        $kind = (string) ($block['kind'] ?? '');
        if ($kind === 'text') {
            $rows .= '<tr><td style="padding:8px 24px;' . $font . 'font-size:16px;line-height:1.5;color:#222222">' . nl2br($h((string) ($block['body'] ?? '')), false) . '</td></tr>';
        } elseif ($kind === 'image') {
            $src = (string) ($block['href'] ?? '');
            if (preg_match('#^https://#i', $src) === 1 && preg_match('/[\s<>"\']/', $src) !== 1) {
                $rows .= '<tr><td style="padding:8px 24px"><img src="' . $h($src) . '" alt="' . $h((string) ($block['alt_text'] ?? '')) . '" style="max-width:100%;height:auto"></td></tr>';
                $images++;
            } else {
                $skipped++;
            }
        } elseif ($kind === 'button') {
            $href = (string) ($block['href'] ?? '');
            if (preg_match('#^https://#i', $href) !== 1 || preg_match('/[\s<>"\']/', $href) === 1) {
                $skipped++;
                continue;
            }
            $label = trim((string) ($block['body'] ?? '')) !== '' ? (string) $block['body'] : 'Läs mer';
            $rows .= '<tr><td style="padding:16px 24px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tbody><tr><td bgcolor="#1f4d3a" style="background-color:#1f4d3a;border-radius:8px">'
                . '<a href="' . $h($href) . '" style="display:inline-block;padding:12px 22px;' . $font . 'font-size:16px;color:#ffffff;text-decoration:none">' . $h($label) . '</a></td></tr></tbody></table></td></tr>';
            $links[] = $href;
        } elseif ($kind === 'divider') {
            $rows .= '<tr><td style="padding:8px 24px"><hr style="border:0;border-top:1px solid #dddddd"></td></tr>';
        } else {
            $unknown++;
        }
    }
    $html = $rows === '' ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff"><tbody>' . $rows . '</tbody></table>';

    return ['html' => $html, 'links' => $links, 'images' => $images, 'skipped' => $skipped, 'unknown' => $unknown];
}

/** Kan kampanjen omvandlas nu? Bara ett block-utkast som inte bekräftats (samma regel som att editorn kan spara). */
function flow_utskick_to_visual_blocked(array $row): string
{
    if ((string) ($row['editor'] ?? 'block') === 'design') {
        return 'Kampanjen är redan visuell.';
    }
    if (flow_utskick_design_editable($row)) {
        return '';
    }
    if ((string) ($row['status'] ?? '') === 'schemalagd' && (int) ($row['confirmed'] ?? 0) === 0) {
        return 'Kampanjen är schemalagd. Töm tiden och spara så att den blir ett utkast, och försök sedan igen.';
    }

    return 'Kampanjen är låst (bekräftad eller utskickad) och kan inte omvandlas.';
}

/**
 * Action nyhetsbrev.to_visual. Bygger design_json ('{}', ingen editorfil) och design_html ur blocken och sparar via
 * flow_utskick_design_save, alltså samma server-vitlista som editorn. Går något fel är kampanjen orörd. Blockraderna
 * raderas aldrig (de ligger kvar i tabellen men editorn läser dem inte). Kundens egen kampanj, ingen annan kunds data.
 *
 * @param array<string, mixed> $post
 */
function flow_utskick_to_visual(array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    $GLOBALS['_FLOW_NEWS_ID'] = $id;
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return flow_utskick_editor_flash('Kampanjen finns inte.');
    }
    $blocked = flow_utskick_to_visual_blocked($row);
    if ($blocked !== '') {
        return flow_utskick_editor_flash($blocked);
    }
    // Bekräftelsen kontrolleras före all skrivåtkomst.
    if ((string) ($post['confirm_ok'] ?? '') !== '1') {
        return flow_utskick_editor_flash('Bekräfta att omvandlingen inte går att ångra.');
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null || !flow_newsletter_has_design_columns($read[0])) {
        return flow_utskick_editor_flash('Den visuella editorn är inte tillgänglig än. Kampanjen är orörd.');
    }
    $built = flow_utskick_blocks_to_design_html(flow_nyhetsbrev_blocks($id));
    if ($built['unknown'] > 0) {
        return flow_utskick_editor_flash('Kampanjen har ' . $built['unknown'] . ' block av okänd typ som inte kan omvandlas. Den är orörd.');
    }
    if ($built['html'] === '') {
        return flow_utskick_editor_flash('Kampanjen har inget innehåll att omvandla. Den är orörd.');
    }
    $clean = flow_utskick_design_sanitize($built['html']);
    if (!$clean['ok'] || $clean['links'] !== $built['links'] || substr_count($clean['html'], '<img') !== $built['images'] || flow_utskick_design_json_error('{}') !== '') {
        return flow_utskick_editor_flash('Innehållet klarar inte editorns kontroll. Kampanjen är orörd.');
    }
    require_once __DIR__ . '/utskick_render.php';
    $precheck = flow_utskick_design_precheck($clean['html']);
    if ($precheck !== '') {
        return flow_utskick_editor_flash($precheck . ' Kampanjen är orörd.');
    }
    try {
        [$pdo] = flow_nyhetsbrev_write();
        // Statuskontrollen sitter i själva skrivningen: en kampanj som hunnit bekräftas, schemaläggas eller skickas ändras inte.
        $upd = $pdo->prepare(
            "UPDATE newsletter_campaigns SET editor = 'design', design_json = ?, design_html = ?, links_json = NULL, updated_at = ?
             WHERE tenant_id = ? AND id = ? AND editor = 'block' AND status = 'utkast' AND confirmed = 0"
        );
        $upd->execute(['{}', $clean['html'], flow_nyhetsbrev_now(), flow_tenant_param(), $id]);
        if ($upd->rowCount() !== 1) {
            return flow_utskick_editor_flash('Kampanjen ändrades under tiden och är orörd. Ladda om sidan.');
        }
    } catch (Throwable) {
        return flow_utskick_editor_flash('Omvandlingen kunde inte sparas. Kampanjen är orörd.');
    }
    $GLOBALS['_FLOW_NEWS_VY'] = 'designa';
    try {
        require_once __DIR__ . '/utskick_events.php';
        flow_utskick_audit($pdo, 'to_visual', $id, 'block till visuell');
    } catch (Throwable) {
    }
    $note = $built['skipped'] > 0 ? ' ' . $built['skipped'] . ' ogiltiga bilder eller knappar hoppades över.' : '';

    return flow_utskick_editor_flash('Omvandlad till visuell editor.' . $note);
}

/**
 * Panelen på blockkampanjens redigeringssida. Knapp med bekräftelse när omvandlingen går, annars en förklaring.
 *
 * @param array<string, mixed> $row
 */
function flow_utskick_to_visual_panel(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $blocked = flow_utskick_to_visual_blocked($row);
    $self = flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id]);
    try {
        $read = flow_nyhetsbrev_read();
        $available = $read !== null && flow_newsletter_has_design_columns($read[0]);
    } catch (Throwable) {
        $available = false;
    }
    if (!$available) {
        return '';
    }
    ob_start();
    ?>
<section class="utsk-panel" data-view="till-visuell">
    <h2 class="notis-section">Visuell editor</h2>
    <?php if ($blocked !== ''): ?>
        <p class="notis-lead" data-to-visual="nej"><?= e($blocked) ?></p>
    <?php else: ?>
    <p class="notis-lead">Öppna brevet i den visuella editorn. Texter, bilder med https-adress, knappar med giltig länk och avdelare följer med. Bilder och knappar utan giltig https-adress tas inte med (antalet visas efteråt), och block av okänd typ stoppar omvandlingen. Detta går inte att ångra: kampanjen öppnas sedan alltid i den visuella editorn och blocken används inte längre (de sparas men visas inte).</p>
    <form class="utsk-meta" method="post" action="<?= e($self) ?>" data-to-visual="form">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="nyhetsbrev.to_visual">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label class="utsk-check"><input type="checkbox" name="confirm_ok" value="1" required> Jag förstår att detta inte går att ångra</label>
        <button class="btn btn-secondary" style="min-height:44px" type="submit">Öppna i visuell editor</button>
    </form>
    <?php endif; ?>
</section>
    <?php

    return (string) ob_get_clean();
}
