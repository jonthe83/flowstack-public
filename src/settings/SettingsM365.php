<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';
require_once dirname(__DIR__) . '/mail_accounts/MailContacts.php';
require_once dirname(__DIR__) . '/mail_calendar/Write.php';

/**
 * Kortet «Mejlkonton» (Microsoft 365) i Inställningar → Integrationer (Mejlkonton PR4). Ritas av flow_integrations_card_html()
 * och tas emot av flow_settings_integration_action() (admin + CSRF är redan kontrollerade där). Bara kund > 1, bara med
 * m365-app.json och bara när kunden inte har egen app (kund 2): annars ''. Tenant ur inloggningen, aldrig ur formuläret.
 * Inget Graph-anrop vid vanlig sidvisning: brevlådelistan hämtas först när admin öppnar «Lägg till brevlåda» (?m365_add=1).
 */

function flow_integ_m365_visible(): bool
{
    return flow_tenant_config_tenant() > 1 && flow_m365_app_enabled() && !flow_m365_has_own_app();
}

const FLOW_M365_RECONSENT_TEXT = 'Flowstack behöver ert godkännande igen för de nya behörigheterna (läsa organisationen och lista användare). En administratör klickar på «Uppdatera behörigheter» och godkänner hos Microsoft.';

/** Texter per felkod (inga Microsoft-texter, inga adresser). */
function flow_integ_m365_error_text(string $e): string
{
    return [
        'invalid' => 'Ogiltig brevlåda.',
        'not_found' => 'Brevlådan hittades inte i er Microsoft 365-organisation, eller så saknar Flowstack behörighet att slå upp den.',
        'domain' => 'Brevlådans domän är inte verifierad i er Microsoft 365-organisation.',
        'unreadable' => 'Flowstack når inte brevlådan (kontrollera behörigheter och eventuell begränsning).',
        'exists' => 'Brevlådan är redan tillagd.',
        'company' => 'Bolaget finns inte eller har redan en brevlåda.',
        'too_many' => 'Högsta antalet brevlådor är nått.',
        'not_connected' => 'Microsoft 365 är inte anslutet.',
        'reconsent' => FLOW_M365_RECONSENT_TEXT,
        'graph' => 'Microsoft svarade inte som väntat. Försök igen om en stund.',
    ][$e] ?? 'Det gick inte att lägga till brevlådan.';
}

/** Sidan som skickar vidare till Microsoft: 200 + meta refresh (303 till extern värd blockeras av CSP form-action, som för Spiris). '' om adressen inte är adminconsent. */
function flow_m365_continue_html(string $url): string
{
    if (!str_starts_with($url, FLOW_M365_CONSENT_URL . '?') || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url) === 1) {
        return '';
    }
    $u = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><meta http-equiv="refresh" content="0;url=' . $u . '"><title>Vidare till Microsoft</title></head>'
        . '<body><p>Du skickas vidare till Microsoft …</p><p><a href="' . $u . '">Fortsätt till Microsoft</a></p></body></html>';
}

/** Skriver sidan ovan som HTTP 200 (ingen Location) och avslutar. */
function flow_m365_continue_page(string $url): never
{
    $html = flow_m365_continue_html($url);
    http_response_code($html === '' ? 500 : 200);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo $html === '' ? 'Microsoft 365-anslutningen kunde inte startas.' : $html;
    flow_finish_http_response();
    exit;
}

/** @return array{url: string, msg: string} Adressen att skicka vidare till, eller tom url och en kvittens. Skickar inte iväg utan session på flow-värden. */
function flow_integ_m365_begin(): array
{
    if (!flow_integ_m365_visible()) {
        return ['url' => '', 'msg' => 'Inte tillgänglig.'];
    }
    if (!flow_host_is_shared()) {
        return ['url' => '', 'msg' => 'Anslutningen görs på ' . flow_primary_public_host() . '.']; // callbacken är fast där och behöver sessionen där
    }
    $p = function_exists('flow_auth_user_person') ? flow_auth_user_person() : null;
    $r = flow_m365_consent_begin(flow_tenant_config_tenant(), is_array($p) ? (string) ($p['id'] ?? '') : '');

    return ['url' => (string) ($r['url'] ?? ''), 'msg' => empty($r['ok']) ? (($r['error'] ?? '') === 'rate_limited' ? 'För många försök. Vänta en stund.' : FLOW_M365_FLASH_FAIL) : ''];
}

/** @param array<string, mixed> $post */
function flow_integ_m365_action(string $action, array $post): string
{
    if (!flow_integ_m365_visible()) {
        return 'Inte tillgänglig.';
    }
    $tenant = flow_tenant_config_tenant();
    switch ($action) {
        case 'installningar.integration_m365_begin':
            if (flow_m365_connection()['connected']) {
                return 'Redan ansluten.';
            }
            $b = flow_integ_m365_begin();
            if ($b['url'] !== '' && flow_m365_continue_html($b['url']) !== '') {
                flow_m365_continue_page($b['url']);
            }

            return $b['msg'] !== '' ? $b['msg'] : FLOW_M365_FLASH_FAIL;
        case 'installningar.integration_m365_add':
            $pick = is_string($post['upn'] ?? null) ? trim($post['upn']) : '';
            $upn = $pick !== '' ? $pick : (is_string($post['upn_text'] ?? null) ? $post['upn_text'] : '');
            $r = flow_m365_mailbox_add($tenant, $upn, is_string($post['company_id'] ?? null) ? $post['company_id'] : '');

            return !empty($r['ok']) ? 'Brevlådan är tillagd. Bara nya mejl från och med nu hämtas.' : flow_integ_m365_error_text((string) ($r['error'] ?? ''));
        case 'installningar.integration_m365_drafts':
            $ok = flow_m365_mailbox_set_drafts($tenant, is_string($post['id'] ?? null) ? $post['id'] : '', ($post['on'] ?? '') === '1');

            return $ok ? 'Inställningen är sparad.' : 'Brevlådan finns inte.';
        case 'installningar.integration_m365_send': // «Skicka från Flowstack» (utskick via Graph från brevlådan, av som standard)
            $ok = flow_m365_mailbox_set_send($tenant, is_string($post['id'] ?? null) ? $post['id'] : '', ($post['on'] ?? '') === '1');

            return $ok ? 'Inställningen är sparad.' : 'Brevlådan finns inte.';
        case 'installningar.integration_m365_calendar': // «Visa upptaget från kalendern» (läsning, av som standard)
            require_once dirname(__DIR__) . '/mail_calendar/Busy.php';

            return flow_mail_calendar_set_busy($tenant, is_string($post['id'] ?? null) ? $post['id'] : '', ($post['on'] ?? '') === '1', 'm365') ? 'Inställningen är sparad.' : 'Brevlådan finns inte.';
        case 'installningar.integration_m365_kalenderskriv': // «Lägg bokningar i kalendern» (bokning → händelse, av som standard)
            return flow_mail_calendar_write_set($tenant, is_string($post['id'] ?? null) ? $post['id'] : '', ($post['on'] ?? '') === '1', 'm365') ? 'Inställningen är sparad.' : 'Brevlådan finns inte.';
        case 'installningar.integration_m365_kontakter':
        case 'installningar.integration_m365_kontakter_forhandsvisa':
        case 'installningar.integration_m365_kontakter_spara':
            return flow_mail_contacts_action('m365', substr($action, strlen('installningar.integration_m365_')), $tenant, $post);
        case 'installningar.integration_m365_reconsent': // «Uppdatera behörigheter»: samma begin som första samtycket, ingen ny OAuth-väg
            if (!flow_m365_connection()['connected']) {
                return 'Microsoft 365 är inte anslutet.';
            }
            if (flow_integ_m365_any_rbac()) { // också serversidan: knappen är dold, men en postad åtgärd ska inte kunna vidga åtkomsten
                return FLOW_M365_RBAC_NOTE;
            }
            $b = flow_integ_m365_begin();
            if ($b['url'] !== '' && flow_m365_continue_html($b['url']) !== '') {
                flow_m365_continue_page($b['url']);
            }

            return $b['msg'] !== '' ? $b['msg'] : FLOW_M365_FLASH_FAIL;
        case 'installningar.integration_m365_test':
            $t = flow_m365_test();

            return $t['checked'] === 0 ? 'Inga brevlådor att testa.' : ($t['ok'] ? 'Testet lyckades för ' . $t['passed'] . ' av ' . $t['checked'] . ' brevlådor.' : 'Testet misslyckades: ' . $t['passed'] . ' av ' . $t['checked'] . ' brevlådor går att läsa.');
        case 'installningar.integration_m365_disconnect':
            if (($post['confirm'] ?? '') !== '1') {
                return 'Bekräfta att du vill koppla från.';
            }
            $r = flow_m365_disconnect_all($tenant);

            return empty($r['ok']) ? 'Det gick inte att koppla från.' : 'Microsoft 365 är frånkopplat. Samtycket ligger kvar hos er tills ni tar bort «Flowstack mejl» under Företagsprogram i Entra admin center.';
    }

    return 'Okänd åtgärd.';
}

function flow_integ_m365_form(string $action, string $inner, string $btn, string $cls = 'btn', string $onclick = ''): string
{
    return '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#integrationer" class="integ-form">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '">' . $inner
        . '<button class="' . e($cls) . '" type="submit"' . ($onclick !== '' ? ' onclick="' . e($onclick) . '"' : '') . '>' . e($btn) . '</button></form>';
}

function flow_integ_m365_guide_html(): string
{
    return '<p class="u-lead">Ni godkänner Flowstack hos Microsoft en gång (som administratör, Global administratör eller Privilegierad rolladministratör). '
        . 'Flowstack skapar då appen «Flowstack mejl» i er organisation och läser bara nya mejl från och med anslutningen; inget äldre hämtas.</p>'
        . '<p class="hint">Behörigheter (applikation): Mail.Read, Mail.Send, Mail.ReadWrite, Calendars.ReadWrite, Contacts.Read, Organization.Read.All och User.Read.All. '
        . 'Tills ni begränsar appen kan den nå <strong>alla</strong> brevlådor i organisationen, även om Flowstack bara använder dem ni kopplar.</p>'
        . '<p><span class="u-lead">Program-id (klient-id) för «Flowstack mejl»</span><br><input type="text" id="m365-client-id" readonly value="' . e(flow_m365_app_client_id()) . '" size="40"> '
        . '<button class="btn" type="button" onclick="if(navigator.clipboard){navigator.clipboard.writeText(document.getElementById(\'m365-client-id\').value)}">Kopiera</button></p>'
        . '<p class="hint">Jämför med Program-id hos Microsoft innan ni godkänner. Appen är ännu inte utgivarverifierad, så Microsoft visar «Overifierad utgivare». Det är väntat.</p>';
}

function flow_integ_m365_rbac_html(): string
{
    $id = flow_m365_app_config()['client_id'] ?? '';

    return '<details class="integ-edit"><summary class="btn">Begränsa till vissa brevlådor (valfritt)</summary>'
        . '<p class="hint">Begränsning ej verifierad. Gör detta efter att ni godkänt Flowstack; kräver rollen Exchange Administrator. Utan sista steget gäller begränsningen inte.</p><ol class="hint">'
        . '<li>PowerShell: <code>Install-Module ExchangeOnlineManagement</code> (en gång), sedan <code>Connect-ExchangeOnline</code>.</li>'
        . '<li>Hämta Objekt-id i Entra admin center → Företagsprogram → «Flowstack mejl». Program-id: <code>' . e($id) . '</code>.</li>'
        . '<li><code>New-ServicePrincipal -AppId ' . e($id) . ' -ObjectId &lt;Objekt-id&gt; -DisplayName "Flowstack mejl"</code></li>'
        . '<li>Märk brevlådorna: <code>Set-Mailbox info@er-doman.example.se -CustomAttribute10 Flowstack</code> och skapa scope: <code>New-ManagementScope -Name "Flowstack brevlådor" -RecipientRestrictionFilter "CustomAttribute10 -eq \'Flowstack\'"</code></li>'
        . '<li>Ge rollerna bara inom scopet, en rad per roll: <code>New-ManagementRoleAssignment -App ' . e($id) . ' -Role "Application Mail.Read" -CustomResourceScope "Flowstack brevlådor"</code>, samma för Application Mail.Send, Application Mail.ReadWrite, Application Calendars.ReadWrite och Application Contacts.Read.</li>'
        . '<li>Kontrollera med <code>Test-ServicePrincipalAuthorization -Identity ' . e($id) . ' -Resource info@er-doman.example.se</code>.</li>'
        . '<li>Återkalla den breda behörigheten: Företagsprogram → «Flowstack mejl» → Behörigheter. Görs om efter varje nytt samtycke.</li>'
        . '<li>Vänta upp till 2 timmar och tryck Testa.</li></ol></details>';
}

const FLOW_M365_RBAC_NOTE = 'Nytt samtycke kan vidga appens åtkomst utanför de valda brevlådorna. Kontakta support.';

/** true när något M365-konto hos kunden är RBAC-begränsat. */
function flow_integ_m365_any_rbac(): bool
{
    $pdo = flow_m365_consent_pdo(null);
    foreach ($pdo instanceof PDO ? (new FlowMailAccountsRepository($pdo))->listForTenant(flow_tenant_config_tenant()) : [] as $a) {
        if ($a['provider'] === 'm365' && (int) $a['rbac_scoped'] === 1) {
            return true;
        }
    }

    return false;
}

/** '' | 'missing' (cachad token saknar Mail.ReadWrite, inget konto är RBAC-begränsat) | 'rbac' (roll saknas och minst ett konto är RBAC-begränsat). */
function flow_integ_m365_roles_state(): string
{
    $pdo = flow_m365_consent_pdo(null);
    if (!$pdo instanceof PDO || !flow_integ_m365_visible() || !flow_m365_connection()['connected']) {
        return '';
    }
    // Lat laddning först här (synligt kort, ansluten kund): inga andra sidor eller kunder laddar filerna (calendar_wave_gate_test).
    require_once dirname(__DIR__) . '/inkorg_auto/svarsutkast_outlook.php';
    require_once dirname(__DIR__) . '/inkorg_graph.php'; // flow_graph_token_cached
    if (flow_svarsutkast_roles_ok(true)['ok'] !== false) {
        return '';
    }
    $state = '';
    foreach ((new FlowMailAccountsRepository($pdo))->listForTenant(flow_tenant_config_tenant()) as $a) {
        if ($a['provider'] === 'm365') {
            if ((int) $a['rbac_scoped'] === 1) {
                return 'rbac'; // nytt samtycke kan vidga appens åtkomst till hela organisationen: ingen knapp
            }
            $state = 'missing';
        }
    }

    return $state;
}

/** Kortet, eller '' när det inte ska synas (kund 1, appfil saknas, egen app). */
function flow_integ_m365_row_html(): string
{
    if (!flow_integ_m365_visible()) {
        return '';
    }
    $conn = flow_m365_connection();
    $h = '<div class="integ-card integ-row integ-wide" id="integ-m365" data-integration="m365" data-state="' . ($conn['connected'] ? 'on' : 'off') . '">'
        . '<div class="integ-head"><h3 class="integ-title">Mejlkonton (Microsoft 365)</h3><span class="integ-pill integ-status ' . ($conn['connected'] ? 'is-on">Ansluten' : 'is-off">Inte ansluten') . '</span></div>'
        . ($conn['connected'] ? '<p class="integ-meta">Entra ' . e(flow_m365_guid_short($conn['guid'])) . ($conn['connected_at'] > 0 ? ' · sedan ' . e(date('Y-m-d', $conn['connected_at'])) : '') . '</p>' : '')
        . flow_integ_m365_guide_html();
    if (!$conn['connected']) {
        $h .= '<div class="settings-actions integ-foot">';
        if (flow_host_is_shared()) {
            $h .= flow_integ_m365_form('installningar.integration_m365_begin', '', 'Koppla Microsoft 365', 'btn btn-primary');
        } else {
            $url = 'https://' . flow_primary_public_host() . '/index.php?p=installningar#integrationer'; // callbacken är fast på flow-värden och behöver sessionen där
            $h .= '<span class="hint">Anslutningen görs på <a href="' . e($url) . '">' . e((string) flow_primary_public_host()) . '</a>. Logga in där och koppla.</span>';
        }

        return $h . '</div></div>';
    }
    // Saknas Mail.ReadWrite (bara cachad token, inget nätanrop vid sidvisning; RBAC-konton saknar claimen med avsikt)
    $rs = flow_integ_m365_roles_state();
    if ($rs === 'missing') {
        $h .= '<p class="hint">Svarsutkast kräver behörigheten Mail.ReadWrite, som saknas.</p>'
            . flow_integ_m365_form('installningar.integration_m365_reconsent', '', 'Uppdatera behörigheter', 'btn btn-primary');
    } elseif ($rs === 'rbac') {
        $h .= '<p class="hint">' . e(FLOW_M365_RBAC_NOTE) . '</p>';
    }
    if (!flow_m365_adapter_send_enabled()) {
        $h .= '<p class="hint">Utskick från Flowstack är inte påslaget än (väntar på godkännande).</p>';
    }
    $h .= '<ul class="integ-m365-boxes">';
    $pdo = flow_m365_consent_pdo(null);
    $accounts = $pdo instanceof PDO ? (new FlowMailAccountsRepository($pdo))->listForTenant(flow_tenant_config_tenant()) : [];
    foreach ($accounts as $a) {
        if ($a['provider'] !== 'm365') {
            continue;
        }
        $on = (int) $a['drafts_enabled'] === 1;
        $cal = (int) $a['feat_calendar'] === 1;
        $snd = (int) $a['send_enabled'] === 1;
        $calw = flow_mail_calendar_write_on((int) $a['tenant_id'], (string) $a['id']);
        $h .= '<li>' . e((string) $a['address']) . ' <span class="hint">' . ($a['status'] === 'ok' ? 'på' : 'av') . ' · Svarsutkast i Outlook: ' . ($on ? 'på' : 'av') . ' · Skicka från Flowstack: ' . ($snd ? 'på' : 'av') . ' (på = svar i inkorgen skickas som riktiga mejl från brevlådan) · Visa upptaget från kalendern: ' . ($cal ? 'på' : 'av') . '</span> '
            . flow_integ_m365_form('installningar.integration_m365_drafts', '<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">', $on ? 'Stäng av utkast' : 'Slå på utkast')
            . flow_integ_m365_form('installningar.integration_m365_send', '<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($snd ? '0' : '1') . '">', $snd ? 'Stäng av utskick' : 'Slå på utskick', 'btn', $snd ? '' : 'return window.confirm(' . json_encode('Slå på utskick? Svar i inkorgen skickas då som riktiga mejl från den här brevlådan.', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) . ')')
            . flow_integ_m365_form('installningar.integration_m365_calendar', '<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($cal ? '0' : '1') . '">', $cal ? 'Dölj upptaget' : 'Visa upptaget')
            . ' <span class="hint">Lägg bokningar i kalendern: ' . ($calw ? 'på' : 'av') . '</span> '
            . flow_integ_m365_form('installningar.integration_m365_kalenderskriv', '<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($calw ? '0' : '1') . '">', $calw ? 'Sluta lägga bokningar i kalendern' : 'Lägg bokningar i kalendern')
            . flow_mail_contacts_html($a, 'installningar.integration_m365_', 'integ-m365') . '</li>';
    }
    $h .= $accounts === [] ? '<li class="hint">Inga brevlådor tillagda än.</li></ul>' : '</ul>';
    if (($_GET['m365_add'] ?? '') === '1') { // Graph anropas bara när admin öppnat formuläret
        $h .= flow_integ_m365_add_form_html();
    } else {
        $h .= '<p><a class="btn" href="' . e(flow_url('index.php?p=installningar&m365_add=1')) . '#integ-m365">Lägg till brevlåda</a></p>';
    }
    $msg = json_encode('Koppla från Microsoft 365? Brevlådorna döljs och hämtningen stoppas.', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT);
    $h .= '<div class="settings-actions integ-foot">' . flow_integ_m365_form('installningar.integration_m365_test', '', 'Testa')
        . flow_integ_m365_form('installningar.integration_m365_disconnect', '<input type="hidden" name="confirm" value="1">', 'Koppla från', 'btn btn-danger-ghost', 'return window.confirm(' . (string) $msg . ')') . '</div>'
        . '<p class="hint">Frånkoppling tar inte bort samtycket i er Microsoft 365: appen «Flowstack mejl» ligger kvar under Företagsprogram i Entra admin center tills ni själva tar bort den.</p>'
        . flow_integ_m365_rbac_html();

    return $h . '</div>';
}

function flow_integ_m365_add_form_html(): string
{
    $c = flow_m365_mailbox_candidates();
    $inner = '';
    if ($c['items'] !== []) {
        $inner .= '<p><label>Brevlåda <select name="upn"><option value="">Välj …</option>';
        foreach ($c['items'] as $it) {
            $inner .= '<option value="' . e($it['upn']) . '">' . e($it['address'] . ($it['name'] !== '' ? ' (' . $it['name'] . ')' : '')) . '</option>';
        }
        $inner .= '</select></label></p>';
    } else {
        $inner .= '<p class="hint">' . ($c['ok'] ? 'Inga fler brevlådor hittades.' : (($c['error'] ?? '') === 'reconsent' ? FLOW_M365_RECONSENT_TEXT : 'Flowstack får inte lista era användare. Ange brevlådans inloggningsnamn (UPN) i stället.')) . '</p>';
    }
    // Fältet är bara ett uppslag: adressen som sparas är den Microsoft Graph returnerar och måste ha en verifierad domän.
    $inner .= '<p><label>Eller ange inloggningsnamn (UPN) <input type="text" name="upn_text" maxlength="191" autocomplete="off" placeholder="info@er-doman.example.se"></label></p>';
    $free = [];
    $taken = flow_graph_mailboxes();
    $acc = flow_m365_account_boxes();
    foreach (flow_company_ids() as $co) {
        if (($taken[$co] ?? '') === '' && !isset($acc[$co])) {
            $free[$co] = flow_company_label_for_ui($co) !== '' ? flow_company_label_for_ui($co) : $co;
        }
    }
    if ($free !== []) {
        $inner .= '<p><label>Bolag (valfritt) <select name="company_id"><option value="">Inget</option>';
        foreach ($free as $co => $label) {
            $inner .= '<option value="' . e((string) $co) . '">' . e($label) . '</option>';
        }
        $inner .= '</select></label></p>';
    }

    $re = ($c['error'] ?? '') === 'reconsent' && !flow_integ_m365_any_rbac() // RBAC-begränsat konto: ingen knapp (som kortet och serversidan)
        ? flow_integ_m365_form('installningar.integration_m365_reconsent', '', 'Uppdatera behörigheter', 'btn btn-primary') : (($c['error'] ?? '') === 'reconsent' ? '<p class="hint">' . e(FLOW_M365_RBAC_NOTE) . '</p>' : '');

    return '<div class="integ-edit">' . $re . flow_integ_m365_form('installningar.integration_m365_add', $inner, 'Lägg till', 'btn btn-primary') . '</div>';
}
