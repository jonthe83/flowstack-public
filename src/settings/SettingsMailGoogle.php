<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/mail_google/dwd.php';
require_once dirname(__DIR__) . '/mail_accounts/DomainProof.php';
require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';
require_once dirname(__DIR__) . '/mail_accounts/MailContacts.php';
require_once dirname(__DIR__) . '/mail_calendar/Write.php';
require_once __DIR__ . '/SettingsDomain.php';

/**
 * Kortet «Mejlkonton (Google Workspace)» på Inställningar (Mejlkonton PR8). Tre steg: 1) domänbevis (TXT), 2) adminguide med klient-id
 * och omfång, 3) brevlådor på verifierad domän. Plus frånkoppling per brevlåda och släpp av domän.
 * Synligt bara för kund > 1 och när google-dwd.json är giltig (annars ingen rad alls). Körs bara av flow_settings_integration_action
 * (admin och CSRF) och ritas inuti kortet Integrationer. Tenanten är alltid den inloggade (flow_tenant_id()), aldrig ur POST.
 * Vilande: inga utskick, inga nätanrop utom via fake i test (flow_google_api). Token visas en gång efter begin och sparas inte.
 */

/** Inloggad kund. Utan tenant.php (smala sidor och tester) blir det kund 1, och kortet stängs. */
function flow_mg_tenant(): int
{
    return function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
}

/** Kortet och åtgärderna gäller bara kund > 1 med giltig google-dwd.json (annars ingen rad och «Inte tillgänglig.»). */
function flow_mg_on(): bool
{
    return flow_mg_tenant() > 1 && flow_google_dwd_enabled();
}

/** Token-raden efter begin, i samma request (visas en gång, sparas aldrig). [] tömmer den (test: en ny request). @return array{name: string, value: string}|null */
function flow_mg_proof_show(?array $set = null): ?array
{
    static $show = null;
    if ($set !== null) {
        $show = $set === [] ? null : $set;
    }

    return $show;
}

function flow_mg_domain_error(string $e): string
{
    return match ($e) {
        'rate_limited' => 'För många försök den här timmen. Försök igen senare.',
        'dns_error' => 'Kunde inte kontrollera, försök igen.',
        'not_found' => 'Hittade ingen TXT-post än. DNS kan ta en stund att uppdateras.',
        'mismatch' => 'TXT-posten finns men värdet stämmer inte. Kopiera värdet igen.',
        'expired' => 'Beviset har gått ut. Visa TXT-posten på nytt.',
        'not_started' => 'Ange domänen och visa TXT-posten först.',
        'claimed_by_other' => 'Domänen kan inte kopplas.',
        'invalid_domain' => 'Ogiltig domän.',
        default => 'Kunde inte kontrollera domänen.',
    };
}

function flow_mg_domain_begin(int $tenant, string $raw): string
{
    $r = flow_mail_domain_proof_begin_limited($tenant, 'google', $raw);
    if (($r['ok'] ?? false) !== true) {
        return flow_mg_domain_error((string) ($r['error'] ?? ''));
    }
    if (!empty($r['verified'])) {
        return 'Domänen är redan verifierad.';
    }
    flow_mg_proof_show(['name' => (string) $r['record_name'], 'value' => (string) $r['record_value']]);

    return 'Lägg till TXT-posten nedan hos din DNS-leverantör och tryck sedan på Kontrollera.';
}

function flow_mg_domain_check(int $tenant, string $raw): string
{
    $r = flow_mail_domain_proof_check_limited($tenant, 'google', $raw);
    if (($r['verified'] ?? false) === true) {
        return 'Domänen är verifierad. Nu kan du koppla brevlådor på den.';
    }

    return flow_mg_domain_error((string) ($r['error'] ?? ''));
}

/** Släpper den egna domänen och kopplar från brevlådor på den (raderas inte). */
function flow_mg_domain_release(int $tenant, string $raw): string
{
    $d = flow_mail_domain_normalize($raw);
    $pdo = flow_tenant_config_pdo();
    if ($d === null || !$pdo instanceof PDO) {
        return 'Ogiltig domän.';
    }
    if (!(new FlowMailProviderClaims($pdo))->release($tenant, 'google', $d)) {
        return 'Domänen finns inte.';
    }
    require_once dirname(__DIR__) . '/mail_calendar/Busy.php';
    $accounts = new FlowMailAccountsRepository($pdo);
    foreach ($accounts->listForTenant($tenant) as $a) {
        if ($a['provider'] === 'google' && str_ends_with((string) $a['address'], '@' . $d)) {
            $accounts->hide($tenant, (string) $a['id']);
            flow_mail_calendar_forget_titles($tenant, (string) $a['id']);
        }
    }

    return 'Domänen är släppt och brevlådorna på den är frånkopplade.';
}

/** Testar med läsprov (users.getProfile) och sparar först när Google godkänner och svarar med samma adress. */
function flow_mg_mailbox_add(int $tenant, array $post): string
{
    $addr = strtolower(trim((string) ($post['address'] ?? '')));
    $company = (string) ($post['company'] ?? '');
    $pdo = flow_tenant_config_pdo();
    if (filter_var($addr, FILTER_VALIDATE_EMAIL) === false || !$pdo instanceof PDO) {
        return 'Ogiltig adress.';
    }
    $companies = flow_app_company_catalog();
    if (($companies !== [] && !isset($companies[$company])) || ($companies === [] && $company !== '')) {
        return 'Välj ett bolag.';
    }
    // Nekas utan att säga varför (en annan kund kan ha föräldradomänen).
    if (!flow_mail_address_domain_allowed($tenant, 'google', $addr, $pdo)) {
        return 'Adressen kan inte kopplas. Verifiera domänen först.';
    }
    $existing = (new FlowMailAccountsRepository($pdo))->findByAddress($tenant, $addr);
    if ($existing !== null && $existing['hidden_at'] === null) {
        return 'Adressen är redan kopplad.'; // före läsprovet: inget Google-anrop i onödan
    }
    // Varje tryck kan bli en tokenbegäran mot Google: högst 20 läsprov per kund och timme.
    if (!flow_mail_proof_rate_ok($tenant, 'mailbox_probe', 20, $pdo)) {
        return 'För många försök den här timmen. Försök igen senare.';
    }
    flow_google_dwd_last_error('');
    $r = flow_google_api($tenant, $addr, 'GET', 'https://gmail.googleapis.com/gmail/v1/users/' . rawurlencode($addr) . '/profile');
    if (($r['ok'] ?? false) !== true) {
        return flow_google_dwd_last_error() === 'unauthorized_client'
            ? 'Adminen har inte godkänt klient-id/omfång än.'
            : 'Kunde inte testa anslutningen. Försök igen senare.';
    }
    if (strtolower((string) ($r['body']['emailAddress'] ?? '')) !== $addr) {
        return 'Anslutningen svarade med ett annat konto. Ingenting kopplades.';
    }
    try {
        (new FlowMailAccountsRepository($pdo))->add($tenant, [
            'provider' => 'google', 'address' => $addr, 'kind' => 'shared', 'company_id' => $company, 'features' => ['mail' => true],
            'status' => 'ok', 'connected_at' => gmdate('Y-m-d H:i:s'), 'scopes_granted' => 'https://www.googleapis.com/auth/gmail.readonly',
        ]);
    } catch (InvalidArgumentException) {
        return 'Adressen är redan kopplad.';
    }

    return 'Brevlådan är kopplad. Utkast är av tills du slår på dem.';
}

/** Döljer brevlådan (status off, utkast av). Raden finns kvar. */
function flow_mg_mailbox_hide(int $tenant, string $id): string
{
    $pdo = flow_tenant_config_pdo();
    $repo = $pdo instanceof PDO ? new FlowMailAccountsRepository($pdo) : null;
    $a = $repo?->find($tenant, $id);
    if ($repo === null || $a === null || $a['provider'] !== 'google') {
        return 'Kontot finns inte.';
    }
    $repo->hide($tenant, $id);
    require_once dirname(__DIR__) . '/mail_calendar/Busy.php';
    flow_mail_calendar_forget_titles($tenant, $id);

    return 'Brevlådan är frånkopplad. Raden finns kvar.';
}

/** «Visa upptaget från kalendern» för en Google-brevlåda (läsning, av som standard). */
function flow_mg_calendar(int $tenant, string $id, bool $on): string
{
    require_once dirname(__DIR__) . '/mail_calendar/Busy.php';

    return flow_mail_calendar_set_busy($tenant, $id, $on, 'google') ? 'Inställningen är sparad.' : 'Kontot finns inte.';
}

/** «Lägg bokningar i kalendern» för en Google-brevlåda (bokning → händelse, av som standard). */
function flow_mg_calendar_write(int $tenant, string $id, bool $on): string
{
    return flow_mail_calendar_write_set($tenant, $id, $on, 'google') ? 'Inställningen är sparad.' : 'Kontot finns inte.';
}

/**
 * Växeln «Svarsutkast i Gmail» per brevlåda (av som standard). Bara drafts_enabled ändras, med tenant i WHERE (setDraftsEnabled). Ingen trigger:
 * själva utkastflödet väntar på PR5b. Som M365-växeln: bara egen kund och bara en synlig Google-rad.
 */
function flow_mg_mailbox_drafts(int $tenant, string $id, bool $on, ?PDO $pdo = null): string
{
    $pdo ??= flow_tenant_config_pdo();
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return 'Kontot finns inte.';
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $a = $repo->find($tenant, $id);
    if ($a === null || $a['provider'] !== 'google' || $a['hidden_at'] !== null || !$repo->setDraftsEnabled($tenant, $id, $on)) {
        return 'Kontot finns inte.';
    }

    return $on ? 'Svarsutkast i Gmail är på för brevlådan.' : 'Svarsutkast i Gmail är av för brevlådan.';
}

/**
 * Åtgärderna installningar.integration_google_*. Anroparen (flow_settings_integration_action) har redan kontrollerat CSRF och admin.
 *
 * @param array<string, mixed> $post
 */
function flow_mail_google_action(array $post): string
{
    $tenant = flow_mg_tenant();
    if (!flow_mg_on()) {
        return 'Inte tillgänglig.';
    }
    $domain = (string) ($post['domain'] ?? '');

    return match ((string) ($post['action'] ?? '')) {
        'installningar.integration_google_domain_begin' => flow_mg_domain_begin($tenant, $domain),
        'installningar.integration_google_domain_check' => flow_mg_domain_check($tenant, $domain),
        'installningar.integration_google_domain_release' => flow_mg_domain_release($tenant, $domain),
        'installningar.integration_google_mailbox_add' => flow_mg_mailbox_add($tenant, $post),
        'installningar.integration_google_calendar' => flow_mg_calendar($tenant, (string) ($post['id'] ?? ''), ($post['on'] ?? '') === '1'),
        'installningar.integration_google_kalenderskriv' => flow_mg_calendar_write($tenant, (string) ($post['id'] ?? ''), ($post['on'] ?? '') === '1'),
        'installningar.integration_google_mailbox_hide' => flow_mg_mailbox_hide($tenant, (string) ($post['id'] ?? '')),
        'installningar.integration_google_mailbox_drafts' => flow_mg_mailbox_drafts($tenant, is_string($post['id'] ?? null) ? $post['id'] : '', ($post['on'] ?? '') === '1'),
        'installningar.integration_google_kontakter', 'installningar.integration_google_kontakter_forhandsvisa', 'installningar.integration_google_kontakter_spara'
            => flow_mail_contacts_action('google', substr((string) $post['action'], strlen('installningar.integration_google_')), $tenant, $post),
        default => 'Okänd åtgärd.',
    };
}

/** Kopieringsfält: skrivskyddat fält och en knapp som kopierar det (inline-handler tillåts av CSP). */
function flow_mg_copy_html(string $id, string $label, string $value): string
{
    return '<p><span class="u-lead">' . e($label) . '</span><br><input type="text" id="' . e($id) . '" readonly value="' . e($value) . '" size="60"> '
        . '<button class="btn" type="button" onclick="if(navigator.clipboard){navigator.clipboard.writeText(document.getElementById(\'' . e($id) . '\').value)}">Kopiera</button></p>';
}

function flow_mg_form(string $inner): string
{
    return '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#mejlkonton-google" class="integ-form">' . flow_csrf_field()
        . '<input type="hidden" name="integration" value="google">' . $inner . '</form>';
}

/** Kortet. Tomt för tenant 1 och när google-dwd.json saknas eller är ogiltig. Anroparen visar det bara för admin. */
function flow_mail_google_card_html(): string
{
    if (!flow_mg_on()) {
        return '';
    }
    $tenant = flow_mg_tenant();
    $pdo = flow_tenant_config_pdo();
    $claims = $pdo instanceof PDO ? array_values(array_filter((new FlowMailProviderClaims($pdo))->forTenant($tenant), static fn (array $r): bool => $r['provider'] === 'google')) : [];
    $accounts = $pdo instanceof PDO ? array_values(array_filter((new FlowMailAccountsRepository($pdo))->listForTenant($tenant), static fn (array $r): bool => $r['provider'] === 'google')) : [];
    $companies = flow_app_company_catalog();
    $clientId = flow_google_dwd_client_id();

    $h = '<section class="u-card" id="mejlkonton-google"><h2>Mejlkonton (Google Workspace)</h2>'
        . '<p class="u-lead">Brevlådor i Google Workspace som Flowstack kan läsa och skicka från. Flowstack kopplar bara de brevlådor du väljer nedan.</p>';

    // Steg 1: domänbevis
    $h .= '<h3>Steg 1. Bevisa domänen</h3><p class="u-lead">Lägg en TXT-post på din domän. Flowstack läser bara DNS och skriver aldrig i den.</p>';
    foreach ($claims as $c) {
        $verified = $c['status'] === 'verified';
        $h .= '<div>' . e((string) $c['external_key']) . ' · ' . ($verified ? 'Verifierad' : 'Väntar på TXT-posten') . ' ' . flow_mg_form('<input type="hidden" name="domain" value="' . e((string) $c['external_key']) . '"><button class="btn" type="submit" name="action" value="installningar.integration_google_domain_release" onclick="return window.confirm(\'Släppa domänen? Brevlådorna på den kopplas från.\')">Släpp domän</button>') . '</div>';
    }
    $show = flow_mg_proof_show();
    if ($show !== null) {
        $h .= '<p>Skapa denna TXT-post (visas bara nu):</p>' . flow_mg_copy_html('mg-proof-name', 'Namn', $show['name']) . flow_mg_copy_html('mg-proof-value', 'Värde', $show['value']);
    }
    $h .= flow_mg_form('<label class="u-field">Domän <input type="text" name="domain" maxlength="191" placeholder="example.se"></label> '
        . '<button class="btn" type="submit" name="action" value="installningar.integration_google_domain_begin">Visa TXT-post</button> '
        . '<button class="btn" type="submit" name="action" value="installningar.integration_google_domain_check">Kontrollera</button>');

    // Steg 2: adminguiden
    $h .= '<h3>Steg 2. Adminguide (görs av Workspace-superadmin)</h3><ol>'
        . '<li>Logga in på admin.google.com som superadmin.</li>'
        . '<li>Gå till Säkerhet → Åtkomst och datakontroll → API-kontroller → <strong>Hantera domänövergripande delegering</strong>.</li>'
        . '<li>Klicka <strong>Lägg till ny</strong> och klistra in klient-id:t nedan.</li>'
        . '<li>Klistra in omfången nedan (kommaseparerade).</li>'
        . '<li>Klicka <strong>Auktorisera</strong>. Vänta upp till några minuter och tryck sedan <strong>Testa och koppla</strong> i steg 3.</li></ol>'
        . ($clientId !== null ? flow_mg_copy_html('mg-client-id', 'Klient-id', $clientId) : '<p class="u-lead">Klient-id saknas i serverns konfiguration.</p>')
        . ($clientId !== null && !flow_google_dwd_client_id_is_flowstack() ? '<p class="hint">Klient-id:t stämmer inte med Flowstacks tjänstekonto. Godkänn det inte förrän support har rättat det.</p>' : '')
        . flow_mg_copy_html('mg-scopes', 'Omfång', flow_google_dwd_scopes_csv())
        . '<p class="u-lead">Googles inställning gäller hela domänen, men Flowstack använder bara de brevlådor du kopplar. Du kan när som helst ta bort posten i Admin-konsolen. Fungerar bara med Google Workspace, inte privata @gmail.com-konton.</p>';

    // Steg 3: brevlådor
    $h .= '<h3>Steg 3. Brevlådor</h3>';
    foreach ($accounts as $a) {
        $on = (int) $a['drafts_enabled'] === 1;
        $cal = (int) $a['feat_calendar'] === 1;
        $calw = flow_mail_calendar_write_on((int) $a['tenant_id'], (string) $a['id']);
        $h .= '<div>' . e((string) $a['address']) . ' · ' . e((string) $a['status']) . ' · ansluten ' . e((string) $a['connected_at']) . ' · Svarsutkast i Gmail: ' . ($on ? 'på' : 'av') . ' · Visa upptaget från kalendern: ' . ($cal ? 'på' : 'av') . ' '
            . flow_mg_form('<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '"><button class="btn" type="submit" name="action" value="installningar.integration_google_mailbox_drafts">' . ($on ? 'Stäng av utkast' : 'Slå på utkast') . '</button>') . ' '
            . flow_mg_form('<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($cal ? '0' : '1') . '"><button class="btn" type="submit" name="action" value="installningar.integration_google_calendar">' . ($cal ? 'Dölj upptaget' : 'Visa upptaget') . '</button>') . ' '
            . ' Lägg bokningar i kalendern: ' . ($calw ? 'på' : 'av') . ' '
            . flow_mg_form('<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><input type="hidden" name="on" value="' . ($calw ? '0' : '1') . '"><button class="btn" type="submit" name="action" value="installningar.integration_google_kalenderskriv">' . ($calw ? 'Sluta lägga bokningar i kalendern' : 'Lägg bokningar i kalendern') . '</button>') . ' '
            . flow_mg_form('<input type="hidden" name="id" value="' . e((string) $a['id']) . '"><button class="btn" type="submit" name="action" value="installningar.integration_google_mailbox_hide" onclick="return window.confirm(\'Koppla från brevlådan?\')">Koppla från</button>')
            . flow_mail_contacts_html($a, 'installningar.integration_google_', 'mejlkonton-google') . '</div>';
    }
    $companyField = '';
    if ($companies !== []) {
        $companyField = '<label class="u-field">Bolag <select name="company">';
        foreach ($companies as $id => $label) {
            $companyField .= '<option value="' . e((string) $id) . '">' . e($label) . '</option>';
        }
        $companyField .= '</select></label> ';
    }
    $h .= flow_mg_form('<label class="u-field">Brevlåda <input type="email" name="address" maxlength="191" placeholder="namn@example.se"></label> ' . $companyField
        . '<button class="btn btn-primary" type="submit" name="action" value="installningar.integration_google_mailbox_add">Testa och koppla</button>');

    return $h . '</section>';
}
