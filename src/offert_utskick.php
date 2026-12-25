<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/quotes/QuotePage.php';
if (is_file(__DIR__ . '/offert_mall_redigera.php')) {
    require_once __DIR__ . '/offert_mall_redigera.php';
}

/** @return list<string> */
function flow_offert_utskick_mall_actions(): array
{
    return ['offert.mall_spara', 'offert.mall_aterstall', 'offert.mall_version', 'offert.mall_fil', 'offert.mall_dolj', 'offert.mall_aterfil'];
}

/**
 * @return array<string, mixed>
 */
function flow_offert_utskick_mall_svar(bool $ok, string $notice, string $error, string $mall, bool $varning = false): array
{
    return [
        'ok' => $ok,
        'error' => $error,
        'sent' => 0,
        'would_send' => false,
        'kind' => 'mall',
        'rows' => [],
        'notice' => $notice,
        'mall' => $mall,
        'varning' => $varning,
    ];
}

/** @param array<string, mixed> $post @return array<string, mixed> */
function flow_offert_utskick_mall_act(array $post): array
{
    $action = (string) ($post['action'] ?? '');
    $mall = trim((string) ($post['mall'] ?? ''));
    if (!function_exists('flow_offert_mall_vem')) {
        return flow_offert_utskick_mall_svar(false, '', 'Mallredigeraren är inte inkopplad.', $mall);
    }
    $actor = flow_offert_mall_vem();
    if ($action === 'offert.mall_spara') {
        $saved = flow_offert_mall_spara_text($mall, (string) ($post['subject'] ?? ''), (string) ($post['body'] ?? ''), $actor, !empty($post['spara_utan']));
        if (!$saved['ok']) {
            return flow_offert_utskick_mall_svar(false, '', $saved['error'], $mall, $saved['varning']);
        }

        return flow_offert_utskick_mall_svar(true, 'Ämne och text sparades. Inget mejl skickades.', '', $mall);
    }
    if ($action === 'offert.mall_aterstall') {
        $back = flow_offert_mall_aterstall($mall, $actor);

        return $back['ok']
            ? flow_offert_utskick_mall_svar(true, 'Mallen är återställd till standard. Inget mejl skickades.', '', $mall)
            : flow_offert_utskick_mall_svar(false, '', $back['error'], $mall);
    }
    if ($action === 'offert.mall_version') {
        $back = flow_offert_mall_ater_version($mall, (int) ($post['rev'] ?? 0), $actor);

        return $back['ok']
            ? flow_offert_utskick_mall_svar(true, 'Versionen används igen. Inget mejl skickades.', '', $mall)
            : flow_offert_utskick_mall_svar(false, '', $back['error'], $mall);
    }
    if ($action === 'offert.mall_fil') {
        try {
            $file = flow_offert_mall_las_bilaga(is_array($_FILES['bilaga'] ?? null) ? $_FILES['bilaga'] : []);
        } catch (InvalidArgumentException $e) {
            return flow_offert_utskick_mall_svar(false, '', $e->getMessage(), $mall);
        }
        $roll = (string) ($post['roll'] ?? 'bilaga');
        $byt = trim((string) ($post['byt'] ?? ''));
        $saved = flow_offert_mall_lagg_till($mall, $file, $actor, $roll, $byt);

        return $saved['ok']
            ? flow_offert_utskick_mall_svar(true, 'Filen sparades. Den gamla filen finns kvar. Inget mejl skickades.', '', $mall)
            : flow_offert_utskick_mall_svar(false, '', $saved['error'], $mall);
    }
    if ($action === 'offert.mall_dolj') {
        $fil = trim((string) ($post['fil'] ?? ''));
        if (str_starts_with($fil, 'up:')) {
            $saved = flow_offert_mall_stang_fil($mall, (int) substr($fil, 3), $actor);
        } else {
            $saved = flow_offert_mall_dolj($mall, $fil, $actor);
        }

        return $saved['ok']
            ? flow_offert_utskick_mall_svar(true, 'Filen tas inte med i utskicket. Den är inte raderad. Inget mejl skickades.', '', $mall)
            : flow_offert_utskick_mall_svar(false, '', $saved['error'], $mall);
    }
    if ($action === 'offert.mall_aterfil') {
        $fil = trim((string) ($post['fil'] ?? ''));
        if (str_starts_with($fil, 'up:')) {
            $saved = flow_offert_mall_oppna_fil($mall, (int) substr($fil, 3), $actor);
        } else {
            $saved = flow_offert_mall_visa_standard($mall, $fil, $actor);
        }

        return $saved['ok']
            ? flow_offert_utskick_mall_svar(true, 'Filen används igen. Inget mejl skickades.', '', $mall)
            : flow_offert_utskick_mall_svar(false, '', $saved['error'], $mall);
    }

    return flow_offert_utskick_mall_svar(false, '', 'okänd åtgärd', $mall);
}

/**
 * @param array<string, mixed>|null $result
 * @param array<string, mixed> $post
 */
function flow_utskick_body(string $flik, ?array $result = null, array $post = []): string
{
    $started = microtime(true);
    $flik = flow_utskick_normalize_flik($flik);
    if (!function_exists('flow_nyhetsbrev_page')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    if ($flik === 'nyhetsbrev') {
        $html = flow_nyhetsbrev_page();
        if (function_exists('flow_timing_span')) {
            flow_timing_span('utskick', microtime(true) - $started);
        }

        return $html;
    }
    $offerAllowed = flow_offert_utskick_allowed();
    $offerDenied = ($flik === 'offerter' || $flik === 'bakat') && !$offerAllowed;
    $needCatalog = $flik === 'notiser' || $flik === 'alla' || $flik === 'offerter';
    $catalog = $needCatalog ? flow_notiser_catalog() : [];
    $offerRows = [];
    $reminders = [];
    foreach ($catalog as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_notiser_is_offer_card($row)) {
            $offerRows[] = $row;
        } else {
            $reminders[] = $row;
        }
    }
    $filter = flow_notiser_filter_from_request();
    $filter['flik'] = $flik;
    $countFilter = $filter;
    $countFilter['st'] = '';
    $visible = flow_notiser_filter($reminders, $filter);
    $counts = $needCatalog
        ? flow_notiser_counts(flow_notiser_filter($reminders, $countFilter))
        : ['all' => 0, 'Aktiv' => 0, 'Av' => 0, 'Problem' => 0];
    $rows = $reminders;
    $offerSplit = true;
    $showNotiser = $flik === 'notiser';
    $showOffer = $flik === 'offerter' && $offerAllowed;
    $showBakat = $flik === 'bakat' && $offerAllowed;
    $offerResult = $result;
    $offerPost = $post;

    $html = (string) require __DIR__ . '/pages/notiser.php';
    if (function_exists('flow_timing_span')) {
        flow_timing_span('utskick', microtime(true) - $started);
    }

    return $html;
}

/**
 * @param array<string, mixed>|null $result
 * @param array<string, mixed> $post
 */
function flow_utskick_render(string $flik, ?array $result, array $post, string $layoutPage = 'utskick'): never
{
    $body = flow_utskick_body($flik, $result, $post);
    if (!function_exists('flow_layout')) {
        require_once __DIR__ . '/layout.php';
    }
    flow_layout('Utskick · FLOW', $layoutPage, $body);
    exit;
}

/** Översikt, påminnelser, offerter och nyhetsbrev. Vanliga länkar, sidan laddas om. */
function flow_utskick_nav(string $flik, bool $offerAllowed): string
{
    $items = [
        'alla' => 'Översikt',
        'notiser' => 'Påminnelser',
    ];
    if ($offerAllowed) {
        $items['offerter'] = 'Offerter';
        $items['bakat'] = 'Skicka bakåt';
    }
    $items['nyhetsbrev'] = 'Nyhetsbrev';
    $html = '<nav class="utsk-nav" aria-label="Utskick">';
    foreach ($items as $key => $label) {
        $on = $flik === $key;
        $href = function_exists('flow_url')
            ? flow_url('index.php?p=utskick&flik=' . rawurlencode($key))
            : 'index.php?p=utskick&flik=' . rawurlencode($key);
        $html .= '<a class="utsk-tab' . ($on ? ' is-on' : '') . '"' . ($on ? ' aria-current="page"' : '') . ' href="' . e($href) . '">' . e($label) . '</a>';
    }
    $html .= '</nav>';

    return $html;
}

function flow_utskick_flash_html(): string
{
    if (!function_exists('flow_flash_text') || !function_exists('flow_flash_html')) {
        return '';
    }
    $flash = flow_flash_text(isset($_GET['flash']) ? (string) $_GET['flash'] : null);

    return $flash ? flow_flash_html($flash) : '';
}

function flow_utskick_quote_on(): bool
{
    if (!function_exists('flow_inkorg_settings_doc')) {
        return false;
    }
    $doc = flow_inkorg_settings_doc();

    return is_array($doc) && !empty($doc['auto_quote_enabled']);
}

/** @param array<string, mixed> $post */
function flow_utskick_handle_offer_post(): never
{
    $answered = flow_offert_utskick_respond('POST', $_POST);
    if ($answered['code'] === 200 && !empty($answered['json'])) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo $answered['html'];
        exit;
    }
    if ($answered['code'] !== 200) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        http_response_code($answered['code']);
        echo $answered['html'];
        exit;
    }
    $result = is_array($answered['result']) ? $answered['result'] : null;
    $bakat = in_array((string) ($_POST['action'] ?? ''), ['offert.backfill_preview', 'offert.backfill_send'], true);
    flow_utskick_render($bakat ? 'bakat' : 'offerter', $result, $_POST);
}

/** Problemtext för en mall (saknad text eller bilaga, notis-problem). Tom sträng när allt är klart. */
function flow_offert_utskick_mall_problem(string $id, ?array $meta = null): string
{
    if ($meta === null) {
        $meta = [];
        $item = flow_offert_mall_post($id);
        $nid = $item !== null && function_exists('flow_offert_mall_notis_id') ? flow_offert_mall_notis_id($item) : '';
        if ($nid !== '' && function_exists('flow_notiser_catalog')) {
            foreach (flow_notiser_catalog() as $nr) {
                if (is_array($nr) && (string) ($nr['id'] ?? '') === $nid) {
                    $meta = ['status' => (string) ($nr['status'] ?? ''), 'problem' => trim((string) ($nr['problem'] ?? ''))];
                }
            }
        }
    }
    $d = [];
    $saknas = trim((string) flow_offert_mall_status($id)['missing']);
    if ($saknas !== '') {
        $d[] = $saknas;
    }
    if ((string) ($meta['status'] ?? '') === 'Problem') {
        $d[] = trim('Problem. ' . (string) ($meta['problem'] ?? ''));
    }

    return implode(' · ', $d);
}

/** Ikonknapp för förhandsvisningen. CSS väljer öga eller öga med streck utifrån data-preview; JS på [data-mall-preview-set] gäller som förut. */
function flow_offert_utskick_forh_ikon(): string
{
    $svg = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">';
    $dolj = '<button class="btn btn-ghost mall-ikon" type="button" data-mall-preview-set="hidden" title="Dölj förhandsvisning" aria-label="Dölj förhandsvisning">'
        . $svg . '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>';
    $visa = '<button class="btn btn-ghost mall-ikon" type="button" data-mall-preview-set="normal" title="Visa förhandsvisning" aria-label="Visa förhandsvisning">'
        . $svg . '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></button>';

    return $dolj . $visa;
}

/**
 * @param array<string, mixed>|null $result
 * @param array<string, mixed> $post
 */
/** Testkopia av EN mall till testmottagaren. Samma åtgärd överallt, så bekräftelsen säger att det bara är den här mallen. */
function flow_offert_utskick_test_one_form(string $id, string $name, string $self, string $csrf, string $label): string
{
    $to = flow_offert_utskick_test_to();
    $confirm = 'Skicka en testkopia av bara mallen ' . $name . ' (en mall, inte alla) till ' . $to . '? Inget mejl går till en kund.';

    return '<form method="post" action="' . e($self) . '&mall=' . e(rawurlencode($id)) . '" onsubmit="return confirm(' . htmlspecialchars(json_encode($confirm, JSON_UNESCAPED_UNICODE), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')">'
        . $csrf . '<input type="hidden" name="action" value="offert.test_send_one"><input type="hidden" name="mall" value="' . e($id) . '">'
        . '<button class="btn btn-ghost" type="submit">' . e($label) . '</button></form>';
}

/** ⋯-menyn: samlar det som inte ska vara primärknapp. Formulären är egna formulär och ligger aldrig inuti spara-formuläret. */
function flow_offert_utskick_meny_html(string $self, string $csrf, string $forst = '', string $sist = ''): string
{
    $to = flow_offert_utskick_test_to();
    $h = '<details class="mall-meny" data-mall-meny><summary class="btn btn-ghost" aria-label="Fler val" title="Fler val">⋯</summary><div class="mall-meny-lista">';
    $h .= $forst;
    $h .= '<form method="post" action="' . e($self) . '">' . $csrf;
    $h .= '<input type="hidden" name="action" value="offert.test_preview"><button class="mall-meny-knapp" type="submit">Testa mallar (visa)</button></form>';
    $h .= '<form method="post" action="' . e($self) . '" onsubmit="return confirm(\'Skicka en testkopia av varje komplett mall till ' . e($to) . '? Inget mejl går till en kund.\')">';
    $h .= $csrf . '<input type="hidden" name="action" value="offert.test_send"><button class="mall-meny-knapp" type="submit">Skicka testkopia till ' . e($to) . '</button></form>';
    $h .= $sist;
    $h .= '</div></details>';

    return $h;
}

function flow_offert_utskick_mall_html(string $id, string $self, string $csrf, array $post, ?array $result): string
{
    $item = flow_offert_mall_post($id);
    if ($item === null) {
        return '<p class="notis-problem">Okänd mall.</p>';
    }
    $standard = flow_offert_mall_standard($item);
    $aktiv = flow_offert_mall_text_aktiv($id);
    $subject = $aktiv['subject'] ?? $standard['subject'];
    $body = $aktiv['body'] ?? $standard['body'];
    $varning = is_array($result) && !empty($result['varning']);
    if ($varning || (is_array($result) && (string) ($result['kind'] ?? '') === 'mall' && trim((string) ($result['error'] ?? '')) !== '')) {
        $subject = (string) ($post['subject'] ?? $subject);
        $body = (string) ($post['body'] ?? $body);
    }
    $krav = flow_offert_mall_krav($item);
    $finns = flow_offert_mall_platshallare($subject . "\n" . $body);
    $av = flow_offert_mall_avsandare($item);
    $exempel = flow_offert_mall_exempel_person((string) $item['company']);
    $htmlBody = flow_offert_mall_render_visning($body, (string) $exempel['hello'], (string) $exempel['first'], (string) $item['company'], (string) $item['key']);
    $eff = flow_offert_mall_effektiva($id);
    $hist = flow_offert_mall_historik($id);
    $stay = $self . '&mall=' . rawurlencode($id);
    $ab = flow_offert_mall_amne_bilagor($id, (string) $item['subject'], (string) $exempel['hello'], (string) $exempel['first']);
    $bolagNamn = ['hq' => 'Huvudbolaget', 'branch' => 'Filialbolaget'][(string) $item['company']] ?? (string) $item['company'];

    // Meny: hjälp, versioner och återställ först, sedan testerna, sist valen för förhandsvisningen.
    $forst = '<details class="mall-meny-del"><summary class="mall-meny-knapp">Hjälp</summary><div class="mall-hjalp">';
    $forst .= flow_offert_mall_forklaring((string) $item['company'], (string) $item['offer']);
    $forst .= '<p class="notis-audit">Avsändare: ' . e($av['namn']) . ($av['epost'] !== '' ? ' · ' . e($av['epost']) : '') . '. Avsändaren ändras inte här. Inget kundmejl skickas när du sparar.</p>';
    if ((string) $item['company'] === 'branch') {
        $south = isset(flow_company_catalog()['branch']) ? flow_company_sender_email('branch') : '';
        if ($south !== '') {
            $forst .= '<p class="notis-audit">Filial skickas från den sydliga avsändaren via ' . e($south) . '.</p>';
        }
    }
    $forst .= '</div></details>';
    if ($hist !== []) {
        $forst .= '<details class="mall-meny-del"><summary class="mall-meny-knapp">Versioner</summary><ul class="mall-hist">';
        foreach ($hist as $rad) {
            $forst .= '<li><span>' . e(substr((string) $rad['created_at'], 0, 16)) . ' · ' . e((string) $rad['actor']) . ' · ';
            $forst .= (string) $rad['kind'] === 'standard' ? 'återställd till standard' : e((string) $rad['subject']);
            $forst .= '</span>';
            if ((string) $rad['kind'] === 'spara' && ($aktiv === null || (int) $rad['id'] !== (int) $aktiv['id'])) {
                $forst .= '<form method="post" action="' . e($stay) . '">' . $csrf;
                $forst .= '<input type="hidden" name="action" value="offert.mall_version"><input type="hidden" name="mall" value="' . e($id) . '">';
                $forst .= '<input type="hidden" name="rev" value="' . (int) $rad['id'] . '">';
                $forst .= '<button class="btn" type="submit">Använd den här</button></form>';
            }
            $forst .= '</li>';
        }
        $forst .= '</ul></details>';
    }
    if ($aktiv !== null) {
        $forst .= '<form method="post" action="' . e($stay) . '">' . $csrf;
        $forst .= '<input type="hidden" name="action" value="offert.mall_aterstall"><input type="hidden" name="mall" value="' . e($id) . '">';
        $forst .= '<button class="mall-meny-knapp" type="submit">Återställ till standard</button></form>';
    }
    $sist = '<button class="mall-meny-knapp" type="button" data-mall-preview-set="full">Visa i helskärm</button>';

    // Toppen: Spara, Skicka test till mig, ikonen för förhandsvisning och ⋯.
    $html = '<header class="mall-topp"><div class="mall-topp-id"><h2 class="mall-namn">' . e((string) $item['name']) . '</h2>';
    $html .= '<p class="mall-meta">' . e($bolagNamn) . ' · Avsändare: ' . e($av['namn']) . ' · '
        . ($aktiv !== null ? 'ändrad av ' . e((string) $aktiv['actor']) . ' ' . e(substr((string) $aktiv['created_at'], 0, 16)) : 'standardtexten används') . '</p></div>';
    $html .= '<div class="mall-topp-knappar"><button class="btn" type="submit" form="mall-spara-form">Spara</button>';
    $html .= flow_offert_utskick_test_one_form($id, (string) $item['name'], $self, $csrf, 'Skicka test till mig');
    $html .= flow_offert_utskick_forh_ikon() . flow_offert_utskick_meny_html($self, $csrf, $forst, $sist) . '</div></header>';

    // Redigeraren (mitten).
    $html .= '<div class="mall-kolumner"><article class="mall-vy mall-redigera">';
    $mallProblem = flow_offert_utskick_mall_problem($id);
    if ($mallProblem !== '') {
        $html .= '<p class="notis-problem" data-mall-problem>' . flow_offert_utskick_safe($mallProblem) . '</p>';
    }
    $html .= '<form id="mall-spara-form" method="post" action="' . e($stay) . '" data-mall-form data-krav="' . e(implode(',', $krav)) . '">';
    $html .= $csrf;
    $html .= '<input type="hidden" name="action" value="offert.mall_spara">';
    $html .= '<input type="hidden" name="mall" value="' . e($id) . '">';
    $html .= '<label class="mall-falt">Ämne<input name="subject" type="text" maxlength="180" required value="' . e($subject) . '"></label>';
    $html .= '<label class="mall-falt">Mejltext<textarea name="body" required>' . e($body) . '</textarea></label>';
    $html .= flow_offert_mall_kundblock((string) $item['company'], (string) $item['offer'], (string) $item['key']);
    $html .= '<p class="notis-audit">Tecken i texten nu: ' . e($finns === [] ? 'inga' : implode(', ', $finns)) . '.</p>';
    if ($krav !== []) {
        $html .= '<p class="notis-audit">Krävs, för de finns i standardtexten: ' . e(implode(', ', $krav)) . '.</p>';
    }
    $html .= '<p class="notis-problem" data-mall-varning' . ($varning ? '' : ' hidden') . '>' . ($varning ? flow_offert_utskick_safe((string) ($result['error'] ?? '')) : '') . '</p>';
    $html .= '<label class="mall-kryss"' . ($varning ? '' : ' hidden') . ' data-mall-utan><input type="checkbox" name="spara_utan" value="1"> Spara ändå, även om en krävd platshållare saknas</label>';
    $html .= '</form>';
    $html .= '<h3 class="notis-section">Bilagor</h3>';
    $html .= '<p class="notis-audit">Filnamn i mejlet: ' . e(implode(', ', $ab['filer'])) . '. Utan egna bilagor bifogas standard-PDF:en. PDF, JPG eller PNG, högst 8 MB. En borttagen fil ligger kvar så att du kan använda den igen.</p>';
    if ($eff['aktiva'] === []) {
        $html .= '<p class="notis-problem">Ingen bifogad fil. Offerten skickas inte förrän en PDF finns.</p>';
    }
    foreach ($eff['aktiva'] as $fil) {
        $token = (string) ($fil['token'] ?? '');
        $oppna = $self . '&mallfil=' . rawurlencode($token);
        $html .= '<div class="mall-fil">';
        $html .= '<a class="mall-oppna" href="' . e($oppna) . '" target="_blank" rel="noopener">' . e((string) ($fil['namn'] ?? '')) . '</a>';
        $html .= '<form method="post" action="' . e($stay) . '" enctype="multipart/form-data">';
        $html .= $csrf . '<input type="hidden" name="action" value="offert.mall_fil"><input type="hidden" name="mall" value="' . e($id) . '">';
        $html .= '<input type="hidden" name="byt" value="' . e((string) ($fil['fil_key'] ?? '')) . '">';
        $html .= '<input type="hidden" name="roll" value="' . e((string) ($fil['roll'] ?? 'bilaga')) . '">';
        $html .= '<input name="bilaga" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>';
        $html .= '<button class="btn" type="submit">Byt ut</button></form>';
        $html .= '<form method="post" action="' . e($stay) . '" onsubmit="return confirm(\'Ta bort filen från mallen? Filen finns kvar och kan användas igen. Inget mejl skickas.\')">';
        $html .= $csrf . '<input type="hidden" name="action" value="offert.mall_dolj"><input type="hidden" name="mall" value="' . e($id) . '">';
        $html .= '<input type="hidden" name="fil" value="' . e((string) ($fil['fil_key'] ?? '')) . '">';
        $html .= '<button class="btn" type="submit">Ta bort</button></form>';
        $html .= '</div>';
    }
    $html .= '<form class="mall-fil" method="post" action="' . e($stay) . '" enctype="multipart/form-data">';
    $html .= $csrf . '<input type="hidden" name="action" value="offert.mall_fil"><input type="hidden" name="mall" value="' . e($id) . '">';
    $html .= '<input type="hidden" name="roll" value="bilaga">';
    $html .= '<label class="mall-falt">Lägg till fil<input name="bilaga" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required></label>';
    $html .= '<button class="btn" type="submit">Lägg till</button></form>';
    if ($eff['dolda'] !== [] || $eff['vilande'] !== []) {
        $html .= '<h3 class="notis-section">Tidigare filer</h3>';
    }
    foreach ($eff['dolda'] as $nyckel) {
        $rubrik = $nyckel === 'std:team' ? 'Standardbilden' : 'Standard-PDF:en';
        $html .= '<div class="mall-fil"><span>' . e($rubrik) . ' är dold, men inte raderad.</span>';
        $html .= '<form method="post" action="' . e($stay) . '">' . $csrf;
        $html .= '<input type="hidden" name="action" value="offert.mall_aterfil"><input type="hidden" name="mall" value="' . e($id) . '">';
        $html .= '<input type="hidden" name="fil" value="' . e($nyckel) . '">';
        $html .= '<button class="btn" type="submit">Använd igen</button></form></div>';
    }
    foreach ($eff['vilande'] as $fil) {
        $token = (string) ($fil['token'] ?? '');
        $oppna = $self . '&mallfil=' . rawurlencode($token);
        $vem = trim((string) ($fil['bort_actor'] ?? ''));
        $html .= '<div class="mall-fil">';
        $html .= '<a class="mall-oppna" href="' . e($oppna) . '" target="_blank" rel="noopener">' . e((string) ($fil['namn'] ?? '')) . '</a>';
        $html .= '<span>sparad' . ($vem !== '' ? ' · borttagen av ' . e($vem) : '') . '</span>';
        $html .= '<form method="post" action="' . e($stay) . '">' . $csrf;
        $html .= '<input type="hidden" name="action" value="offert.mall_aterfil"><input type="hidden" name="mall" value="' . e($id) . '">';
        $html .= '<input type="hidden" name="fil" value="' . e((string) ($fil['fil_key'] ?? '')) . '">';
        $html .= '<button class="btn" type="submit">Använd igen</button></form></div>';
    }
    $html .= '</article>';

    // Förhandsvisningen (höger). Serverritad av den laddade texten; live-uppdatering kommer i PR 3.
    $html .= '<aside class="mall-forh" aria-label="Så ser kunden det">';
    $html .= '<div class="mall-forh-topp"><h3 class="notis-section">Så ser kunden det</h3>';
    $html .= '<button class="btn btn-ghost mall-forh-stang" type="button" data-mall-preview-set="back">Stäng helskärm</button></div>';
    $html .= '<p class="notis-audit">Färdigt exempel för ' . e((string) ($exempel['name'] ?? 'Anna Exempel')) . '. Hälsningen, brevet och kontaktuppgifterna sist är det som syns. Inget skrivs ovanför hälsningen.</p>';
    $html .= '<p class="notis-audit">Så ser kunden det · uppdateras när du skriver</p>';
    $html .= '<p class="notis-audit">Ämne som går ut: <strong class="mall-forh-amne" data-mall-forh-amne>' . e($ab['subject']) . '</strong></p>';
    $html .= '<div class="mall-forhands">' . $htmlBody . '</div>';
    $html .= '</aside></div>';
    $html .= '<script>(function(){var form=document.querySelector("[data-mall-form]");if(!form){return;}form.addEventListener("submit",function(ev){var krav=(form.getAttribute("data-krav")||"").split(",").filter(Boolean);var text=(form.querySelector("[name=body]")||{}).value||"";var amne=(form.querySelector("[name=subject]")||{}).value||"";var allt=amne+"\\n"+text;var borta=krav.filter(function(t){return allt.indexOf(t)===-1;});var box=form.querySelector("[name=spara_utan]");var rad=form.querySelector("[data-mall-utan]");var warn=form.querySelector("[data-mall-varning]");if(!borta.length){return;}if(box&&box.checked){return;}ev.preventDefault();if(rad){rad.hidden=false;}if(warn){warn.hidden=false;warn.textContent="Platshållaren "+borta.join(", ")+" finns i standardtexten och saknas nu. Kryssa i rutan för att spara ändå.";}});})();</script>';

    return $html;
}
function flow_offert_utskick_html(?array $result, array $post = []): string
{
    $on = flow_utskick_quote_on();
    $kind = (string) ($result['kind'] ?? '');
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $notice = '';
    $error = trim((string) ($result['error'] ?? ''));
    if ($kind === 'enable' && !empty($result['ok'])) {
        $notice = !empty($result['changed'])
            ? 'Skicka offerter automatiskt är på. Inget mejl skickades.'
            : 'Den var redan på. Inget mejl skickades.';
    } elseif ($kind === 'test' && (int) ($result['dry'] ?? 0) === 1) {
        $notice = 'Inget skickades. Listan visar vad en testkopia skulle innehålla.';
    } elseif ($kind === 'test' && !empty($result['ok']) && !empty($result['one'])) {
        $notice = (int) ($result['sent'] ?? 0) === 1
            ? 'Skickade en testkopia av just den här mallen till ' . flow_offert_utskick_test_to() . '. Inget ärende ändrades.'
            : 'Ingen testkopia skickades: mallen är inte komplett. Inget mejl gick någonstans.';
    } elseif ($kind === 'test' && !empty($result['ok'])) {
        $notice = 'Skickade ' . (int) ($result['sent'] ?? 0) . ' testkopior till ' . flow_offert_utskick_test_to() . '. Inget ärende ändrades.';
    } elseif ($kind === 'mall' && !empty($result['ok'])) {
        $notice = trim((string) ($result['notice'] ?? ''));
        if ($notice === '') {
            $notice = 'Sparat. Inget mejl skickades.';
        }
    } elseif ($error !== '') {
        $notice = '';
    }
    $self = function_exists('flow_url') ? flow_url('index.php?p=utskick&flik=offerter') : 'index.php?p=utskick&flik=offerter';
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $html = '<section class="notis-offer">';
    if ($notice !== '') {
        $html .= '<p class="notis-banner is-info">' . flow_offert_utskick_safe($notice) . '</p>';
    }
    if ($error !== '') {
        $html .= '<p class="notis-banner is-warn">' . flow_offert_utskick_safe($error) . '</p>';
    }
    // Statusraden ligger kompakt i listhuvudet.
    $status = '<div class="notis-offer-status"><span class="notis-offer-label">Skicka offerter automatiskt</span>';
    $status .= '<span class="notis-status ' . ($on ? 'is-aktiv' : 'is-av') . '">' . ($on ? 'På' : 'Av') . '</span>';
    $status .= '<span class="notis-lead">' . ($on
        ? 'Nya kvalificerade ärenden får offert automatiskt.'
        : 'Automatiken är av. Inget kundmejl går ut förrän den slås på, eller du skickar en offert manuellt.') . '</span>';
    if (!$on) {
        $status .= '<form method="post" action="' . e($self) . '" onsubmit="return confirm(\'Slå på Skicka offerter automatiskt? Befintliga ärenden får inget mejl av det här klicket.\')">';
        $status .= $csrf . '<input type="hidden" name="action" value="offert.enable"><button class="btn btn-ghost" type="submit">Slå på</button></form>';
    }
    $status .= '</div>';
    $openMall = trim((string) ($post['mall'] ?? ''));
    if ($openMall === '' && isset($_GET['mall'])) {
        $openMall = trim((string) $_GET['mall']);
    }
    if (is_array($result) && trim((string) ($result['mall'] ?? '')) !== '') {
        $openMall = trim((string) $result['mall']);
    }
    $mallOppen = $openMall !== '' && function_exists('flow_offert_mall_post') && flow_offert_mall_post($openMall) !== null;
    if (!function_exists('flow_offert_mall_katalog')) {
        $html .= $status;
        if ($kind === 'test') {
            $html .= flow_offert_utskick_testtabell_html($rows);
        }
        $html .= '</section>';

        return $html;
    }
    $bolag = ['hq' => 'Huvudbolaget', 'branch' => 'Filialbolaget'];
    $produkter = ['sol' => 'Sol', 'batteri' => 'Batteri', 'laddbox' => 'Elbilsladdare'];
    $katalog = flow_offert_mall_katalog();
    $grupper = [];
    foreach ($bolag as $bKey => $bNamn) {
        foreach ($produkter as $pKey => $pNamn) {
            $grupper[] = [$bKey, $pKey, $bNamn . ' · ' . $pNamn, array_values(array_filter($katalog, static fn (array $i): bool => (string) $i['company'] === $bKey && (string) $i['offer'] === $pKey))];
        }
    }
    $kanda = array_merge(...array_map(static fn (array $g): array => array_map(static fn (array $i): string => (string) $i['id'], $g[3]), $grupper));
    $grupper[] = ['ovrigt', 'ovrigt', 'Övrigt', array_values(array_filter($katalog, static fn (array $i): bool => !in_array((string) $i['id'], $kanda, true)))];
    $paAv = [];
    $notisMeta = [];
    if (function_exists('flow_notiser_catalog')) {
        foreach (flow_notiser_catalog() as $nr) {
            if (is_array($nr)) {
                $nid = (string) ($nr['id'] ?? '');
                $paAv[$nid] = !array_key_exists('enabled', $nr) || !empty($nr['enabled']);
                $notisMeta[$nid] = [
                    'status' => (string) ($nr['status'] ?? ''),
                    'problem' => trim((string) ($nr['problem'] ?? '')),
                    'last_used' => trim((string) ($nr['last_used'] ?? '')),
                ];
            }
        }
    }
    // Layoutroten: lista | redigerare | förhandsvisning. data-preview = normal, hidden eller full (bara normal och hidden sparas i localStorage av utskick-offerter.js; full är tillfälligt).
    $html .= '<div class="mall-layout" data-mall-layout data-preview="normal">';
    $html .= '<script>(function(){try{var m=localStorage.getItem("flow.utskick.offerter.preview");if(m==="hidden"){document.currentScript.parentNode.setAttribute("data-preview",m);}}catch(e){}})();</script>';
    $html .= '<nav class="mall-lista" data-mall-lista aria-label="Offertmallar"><div class="mall-lista-topp">' . $status . '</div>';
    foreach ($grupper as [$bKey, $pKey, $rubrik, $grupp]) {
        if ($grupp === []) {
            continue;
        }
        $html .= '<h3 class="mall-grupp" data-bolag="' . e($bKey) . '" data-produkt="' . e($pKey) . '">' . e($rubrik) . '</h3><ul class="mall-rader">';
        foreach ($grupp as $item) {
            $itemId = (string) $item['id'];
            $notisId = function_exists('flow_offert_mall_notis_id') ? flow_offert_mall_notis_id($item) : '';
            $meta = $notisMeta[$notisId] ?? [];
            $href = $self . '&mall=' . rawurlencode($itemId);
            // Raden är kompakt: rubrik och «Senast …». Ett problem syns bara som en prick; texten finns i redigeraren.
            $problem = flow_offert_utskick_mall_problem($itemId, $meta);
            $problemSafe = flow_offert_utskick_safe($problem); // maskad och escapad en gång, för title och aria-label
            $rad = '<span class="notis-used">Senast ' . flow_offert_utskick_safe((string) ($meta['last_used'] ?? '') !== '' ? (string) $meta['last_used'] : 'aldrig') . '</span>';
            $toggle = '';
            if ($notisId !== '') {
                $pa = $paAv[$notisId] ?? true;
                $toggle = '<form class="notis-switch" method="post" action="' . e($mallOppen ? $self . '&mall=' . rawurlencode($openMall) : $self) . '">' . $csrf
                    . '<input type="hidden" name="action" value="notiser.toggle"><input type="hidden" name="flik" value="offerter"><input type="hidden" name="id" value="' . e($notisId) . '">'
                    . '<input type="hidden" name="enabled" value="' . ($pa ? '0' : '1') . '">'
                    . '<button class="btn notis-toggle' . ($pa ? ' is-on' : '') . '" type="submit" aria-pressed="' . ($pa ? 'true' : 'false') . '" title="' . ($pa ? 'Läge: På. Klicka för att stänga av.' : 'Läge: Av. Klicka för att sätta på.') . '">' . ($pa ? 'På' : 'Av') . '</button></form>';
            }
            $vald = $mallOppen && $itemId === $openMall;
            $html .= '<li class="mall-rad' . ($vald ? ' is-on' : '') . '" data-href="' . e($href) . '"><div class="mall-rad-namn"><a href="' . e($href) . '"' . ($vald ? ' aria-current="page"' : '') . '>'
                . ($problem !== '' ? '<span class="mall-rad-prick" role="img" title="' . $problemSafe . '" aria-label="Problem: ' . $problemSafe . '"></span>' : '')
                . e(flow_offert_mall_listnamn($item)) . '</a>' . $toggle . '</div>'
                . '<div class="mall-rad-status">' . $rad . '</div></li>';
        }
        $html .= '</ul>';
    }
    $html .= '</nav><div class="mall-yta">';
    if ($mallOppen) {
        $html .= flow_offert_utskick_mall_html($openMall, $self, $csrf, $post, $result);
    } else {
        $html .= '<header class="mall-topp"><div class="mall-topp-id"></div><div class="mall-topp-knappar">' . flow_offert_utskick_meny_html($self, $csrf) . '</div></header>';
        $html .= '<p class="mall-tom">Välj en mall till vänster.</p>';
    }
    $html .= '</div></div>';
    if ($kind === 'test') {
        $html .= flow_offert_utskick_testtabell_html($rows);
    }
    $html .= '<script>(function(){var rows=document.querySelectorAll("[data-mall-lista] li[data-href]");for(var i=0;i<rows.length;i++){rows[i].addEventListener("click",function(ev){if(ev.target&&ev.target.closest&&ev.target.closest("a,form,button")){return;}var href=this.getAttribute("data-href");if(href){window.location.href=href;}});}})();</script>';
    $html .= '</section>';

    return $html;
}
/**
 * Kompakt resultattabell för «Testa mallar (visa)».
 *
 * @param array<int, mixed> $rows
 */
function flow_offert_utskick_testtabell_html(array $rows): string
{
    $html = '<div class="notis-table-wrap"><table class="notis-table"><tr><th>Mall</th><th>Ämne</th><th>Filer</th><th>Saknas</th><th>Resultat</th></tr>';
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $files = [];
        foreach ((array) ($row['files'] ?? []) as $file) {
            $files[] = (string) $file;
        }
        $html .= '<tr><td>' . flow_offert_utskick_safe((string) ($row['name'] ?? '')) . '</td><td>'
            . flow_offert_utskick_safe((string) ($row['amne'] ?? '')) . '</td><td>'
            . flow_offert_utskick_safe(implode(', ', $files)) . '</td><td>'
            . flow_offert_utskick_safe((string) ($row['missing'] ?? '')) . '</td><td>'
            . flow_offert_utskick_safe(flow_offert_utskick_outcome($row)) . '</td></tr>';
    }

    return $html . '</table></div>';
}

/**
 * Utskick bakåt: egen flik. Skicka-knappen finns bara efter en lyckad förhandsgranskning.
 *
 * @param array<string, mixed>|null $result
 * @param array<string, mixed> $post
 */
function flow_offert_utskick_bakat_html(?array $result, array $post = []): string
{
    $days = flow_offert_utskick_days($post);
    $kind = (string) ($result['kind'] ?? '');
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $would = 0;
    foreach ($rows as $row) {
        if (is_array($row) && (string) ($row['action'] ?? '') === 'would_send') {
            $would++;
        }
    }
    $previewed = $kind === 'backfill' && (int) ($result['dry'] ?? 0) === 1;
    $sendConfirm = $previewed
        ? 'Skicka ' . $would . ' offerter till kunder? Högst 25 per klick. En rad som redan är mailad eller redan har offert hoppas över.'
        : 'Skicka offerter bakåt i tiden, högst 25, för de dagar som står i fältet? Det mejlar kunder.';
    $notice = '';
    $error = trim((string) ($result['error'] ?? ''));
    if ($kind === 'backfill' && (int) ($result['dry'] ?? 0) === 1) {
        $notice = 'Inget skickades. ' . $would . ' skulle skickas.';
    } elseif ($kind === 'backfill' && !empty($result['ok'])) {
        $notice = 'Klart. ' . (int) ($result['sent'] ?? 0) . ' offerter skickades.';
    }
    $self = function_exists('flow_url') ? flow_url('index.php?p=utskick&flik=bakat') : 'index.php?p=utskick&flik=bakat';
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $html = '<section class="notis-offer">';
    if ($notice !== '') {
        $html .= '<p class="notis-banner is-info">' . flow_offert_utskick_safe($notice) . '</p>';
    }
    if ($error !== '') {
        $html .= '<p class="notis-banner is-warn">' . flow_offert_utskick_safe($error) . '</p>';
    }
    $html .= '<h2 class="notis-section">Utskick bakåt</h2>';
    $html .= '<p class="notis-lead">Förhandsgranska först. Knappen för att skicka visas bara efter en lyckad förhandsgranskning.</p>';
    $html .= '<div class="notis-bar">';
    $html .= '<nav class="notis-seg" aria-label="Läge">';
    foreach (['' => 'Alla lägen', 'would_send' => 'Skulle skickas', 'sent' => 'Skickad', 'redan_mailad' => 'Redan mailad', 'ovrigt' => 'Övrigt'] as $value => $label) {
        $html .= '<button type="button"' . ($value === '' ? ' class="is-on"' : '') . ' data-offer-st="' . e($value) . '">' . e($label) . '</button>';
    }
    $html .= '</nav>';
    $html .= '<label class="notis-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></svg>'
        . '<input type="search" data-offer-q maxlength="80" placeholder="Sök kund, produkt eller ort" aria-label="Sök kund, produkt eller ort"></label>';
    if ($kind === 'backfill') {
        $antal = count(array_filter($rows, 'is_array'));
        $html .= '<span class="notis-res"><b data-offer-shown>' . $antal . '</b> av <span data-offer-total>' . $antal . '</span> rader</span>';
    }
    $html .= '</div>';
    $html .= '<form class="notis-offer-acts" method="post" action="' . e($self) . '">' . $csrf;
    $html .= '<label class="notis-days">Dagar <input name="days" type="number" min="1" max="365" value="' . $days . '"></label>';
    $html .= '<button class="btn btn-ghost" type="submit" name="action" value="offert.backfill_preview">Förhandsgranska utskick bakåt</button>';
    if ($previewed && !empty($result['ok'])) {
        $html .= '<button class="btn btn-dark" type="submit" name="action" value="offert.backfill_send" onclick="return confirm(' . htmlspecialchars(json_encode($sendConfirm), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')">Skicka offerter till dessa</button>';
    }
    $html .= '</form>';
    if ($kind === 'backfill') {
        $html .= '<div class="notis-table-wrap"><table class="notis-table" data-offer-table><tr><th>Id</th><th>Kund</th><th>Produkt</th><th>Ort</th><th>Mall</th><th>Läge</th></tr>';
        // Sökbar text är den maskerade visningen, så att attributet inte läcker det maskeringen döljer.
        $mask = static fn (string $t): string => function_exists('flow_auto_mask_text') ? flow_auto_mask_text($t) : $t;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $action = (string) ($row['action'] ?? '');
            $bucket = in_array($action, ['would_send', 'sent', 'redan_mailad'], true) ? $action : 'ovrigt';
            $id = (string) ($row['id'] ?? '');
            $name = (string) ($row['name'] ?? '');
            $product = (string) ($row['product'] ?? '');
            $ort = trim((string) ($row['ort'] ?? ''));
            $mallText = flow_offert_utskick_mall_label($row);
            $laget = (string) ($row['status'] ?? '') . ' · ' . flow_offert_utskick_outcome($row);
            $sokText = implode(' ', array_map($mask, [$id, $name, $product, $ort, $mallText, $laget]));
            $sok = function_exists('mb_strtolower') ? mb_strtolower($sokText, 'UTF-8') : strtolower($sokText);
            $pill = ['would_send' => 'is-ice', 'sent' => 'is-aktiv'][$bucket] ?? 'is-av';
            $html .= '<tr data-action="' . e($bucket) . '" data-q="' . e($sok) . '"><td>' . flow_offert_utskick_safe($id) . '</td><td>'
                . flow_offert_utskick_safe($name) . '</td><td>'
                . flow_offert_utskick_safe($product) . '</td><td>'
                . flow_offert_utskick_safe($ort) . '</td><td>'
                . flow_offert_utskick_safe($mallText) . '</td><td>'
                . '<span class="notis-status ' . $pill . '">' . flow_offert_utskick_safe($laget) . '</span></td></tr>';
        }
        $html .= '</table></div>';
        $html .= '<p class="notis-empty" data-offer-empty hidden>Inga rader i urvalet.</p>';
        $html .= '<script>(function(){function go(){var table=document.querySelector("[data-offer-table]");if(!table){return;}var st="";var q="";var rows=table.querySelectorAll("tr[data-action]");var input=document.querySelector("[data-offer-q]");var shown=document.querySelector("[data-offer-shown]");var empty=document.querySelector("[data-offer-empty]");var segs=document.querySelectorAll("[data-offer-st]");function fo(s){return window.FlowSearch?window.FlowSearch.fold(s):String(s||"").toLowerCase();}function paint(){var terms=fo(q).split(/\\s+/).filter(Boolean);var n=0;for(var i=0;i<rows.length;i++){var row=rows[i];var hay=row._fsq!==undefined?row._fsq:(row._fsq=fo(row.getAttribute("data-q")||""));var ok=st===""||row.getAttribute("data-action")===st;for(var j=0;ok&&j<terms.length;j++){if(hay.indexOf(terms[j])===-1){ok=false;}}row.hidden=!ok;if(ok){n++;}}if(shown){shown.textContent=String(n);}if(empty){empty.hidden=n!==0;}}for(var k=0;k<segs.length;k++){segs[k].addEventListener("click",function(){st=this.getAttribute("data-offer-st")||"";for(var m=0;m<segs.length;m++){segs[m].classList.toggle("is-on",(segs[m].getAttribute("data-offer-st")||"")===st);}paint();});}if(input){var attach=function(){window.FlowSearch.attach(input,{minLen:1,debounce:180,url:false,onLocal:function(n,raw){q=raw||"";paint();}});};if(window.FlowSearch){attach();}else{document.addEventListener("DOMContentLoaded",attach);}}}if(document.querySelector("[data-offer-table]")){go();}})();</script>';
    }
    $html .= '</section>';

    return $html;
}

/**
 * Läsande förhandsvisning av osparad text (KOM-111 PR 3). Skriver inget och skickar inget.
 * Samma renderare och exempelperson som den sparade förhandsvisningen.
 *
 * @param array<string, mixed> $post
 * @return array{ok:bool,html:string,subject:string,error:string,sent:int}
 */
function flow_offert_utskick_forhands(array $post): array
{
    $item = flow_offert_mall_post((string) ($post['mall'] ?? ''));
    if ($item === null) {
        return ['ok' => false, 'html' => '', 'subject' => '', 'error' => 'Okänd mall.', 'sent' => 0];
    }
    $exempel = flow_offert_mall_exempel_person((string) $item['company']);
    $hello = (string) $exempel['hello'];
    $namn = (string) $exempel['first'];
    $html = flow_offert_mall_render_visning((string) ($post['body'] ?? ''), $hello, $namn, (string) $item['company'], (string) $item['key']);
    $amne = str_replace(['{{HELLO}}', '{{NAMN}}'], [$hello, $namn], (string) ($post['subject'] ?? ''));
    $amne = trim((string) preg_replace('/\s+/u', ' ', $amne));
    if ($amne === '') {
        $amne = (string) preg_replace('/\s+/u', ' ', trim((string) $item['subject']));
    }

    return ['ok' => true, 'html' => $html, 'subject' => $amne, 'error' => '', 'sent' => 0];
}

/**
 * @param array<string, mixed> $post
 * @return array{code:int,html:string,result:array<string,mixed>|null,json?:bool}
 */
function flow_offert_utskick_respond(string $method, array $post): array
{
    if (!flow_offert_utskick_allowed()) {
        return ['code' => 403, 'html' => 'Bara admin.', 'result' => null];
    }
    $method = strtoupper($method);
    if ($method === 'POST') {
        $token = (string) ($post['_csrf'] ?? '');
        if (!function_exists('flow_csrf_ok') || !flow_csrf_ok($token)) {
            return ['code' => 419, 'html' => 'Ogiltig session. Ladda om sidan.', 'result' => null];
        }
        if ((string) ($post['action'] ?? '') === 'offert.mall_forhands') {
            $svar = flow_offert_utskick_forhands($post);

            return ['code' => 200, 'html' => (string) json_encode($svar, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 'result' => $svar, 'json' => true];
        }
        $result = flow_offert_utskick_act($post);

        $bakat = in_array((string) ($post['action'] ?? ''), ['offert.backfill_preview', 'offert.backfill_send'], true);

        return ['code' => 200, 'html' => $bakat ? flow_offert_utskick_bakat_html($result, $post) : flow_offert_utskick_html($result, $post), 'result' => $result];
    }

    return ['code' => 200, 'html' => flow_offert_utskick_html(null, $post), 'result' => null];
}

/** POST p=offertutskick. GET styrs om från index.php till fliken Offerter. */
function flow_offert_utskick_page(): void
{
    if (strtolower((string) ($_GET['p'] ?? '')) !== 'offertutskick') {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        return;
    }
    flow_utskick_handle_offer_post();
}
