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
require_once __DIR__ . '/../flow_only.php';

/**
 * Nedre delen av Användare för kunder (alla kunder): kortet Tvåstegsverifiering, tabellen Personer och sidokortet Bjud in användare (KOM-68).
 * Bara ritning. Samma action-värden och samma hanterare som förut (src/users/UsersPage.php, src/login_settings.php,
 * src/account_invite_add.php). Kunden kommer från anroparen (inloggningen), aldrig ur ett formulär. Ingen SQL här.
 * Samma vy för alla kunder (inklusive Flow).
 */

require_once dirname(__DIR__) . '/login_settings.php';

/** Kortet «Tvåstegsverifiering»: segmenterad kontroll och Spara-knapp; servern kräver en bekräftelse (två steg) innan nivån ändras. */
function flow_users_mfa_card_html(int $tenant): string
{
    $policy = flow_mfa_policy($tenant);
    $h = '<section class="u-card policy-card"><h2>Tvåstegsverifiering</h2>'
        . '<p class="u-lead">Tvåstegsverifiering (MFA) med autentiseringsapp är frivillig. Välj här vilka som måste använda den på app.example.com. Den som redan har satt upp MFA får alltid frågan.</p>'
        . '<form method="post" action="' . e(flow_url('index.php?p=inloggdiag')) . '#roller">'
        . flow_csrf_field() . '<input type="hidden" name="action" value="tenant.mfa_policy"><div class="mfa-row">'
        . '<div class="seg" role="radiogroup" aria-label="MFA-policy">';
    foreach (FLOW_MFA_POLICIES as $value => $label) {
        $h .= '<label><input type="radio" name="mfa_policy" value="' . e($value) . '"' . ($policy === $value ? ' checked' : '') . '><span>' . e($label) . '</span></label>';
    }

    return $h . '</div><span class="hint">Du får en bekräftelse innan nivån ändras.</span>'
        . '<button class="btn-prim" type="submit">Spara</button></div></form></section>';
}

/** Sidokortet «Bjud in användare». Samma fält och hidden-fält som flow_account_invite_section_html. */
function flow_users_invite_side_html(string $url): string
{
    return '<aside class="u-card invite-side" id="bjud-in" aria-labelledby="invite-title"><h2 id="invite-title">Bjud in användare</h2>'
        . '<p class="u-lead">' . flow_copy('Den inbjudne får en aktiveringslänk med mejl och väljer lösenord. Tvåstegsverifiering krävs bara om kunden kräver det, annars är den frivillig under Inställningar. Länken gäller i 48 timmar. En adress som redan används för inloggning går inte att bjuda in.', 'Skriv e-postadressen så får personen en länk för att aktivera sitt konto.') . '</p>'
        . '<form method="post" action="' . e($url) . '" autocomplete="off">' . flow_csrf_field() . '<input type="hidden" name="action" value="account.invite">'
        . '<label class="u-field"><span>E-post</span><input class="u-input" type="email" name="email" required maxlength="191" placeholder="namn@example.se"></label>'
        . '<label class="u-field"><span>Namn (valfritt)</span><input class="u-input" type="text" name="name" maxlength="120" placeholder="För- och efternamn"></label>'
        . '<div class="drawer-actions"><button class="btn-prim" type="submit">Bjud in</button></div>'
        . (flow_copy_core() ? '<p class="u-lead" style="font-size:12.5px;margin-top:10px">Länken gäller i 48 timmar.</p>' : '')
        . '</form></aside>';
}

/** En personcell: avatar + namn, e-postadressen under när den skiljer sig från namnet. */
function flow_users_person_cell(string $name, string $email): string
{
    $name = trim($name) !== '' ? trim($name) : $email;
    $sub = $email !== '' && strcasecmp($name, $email) !== 0 ? '<div class="hint person-mail">' . e($email) . '</div>' : '';

    return '<span class="who">' . flow_resp_avatar($name, $email) . e($name) . '</span>' . $sub;
}

/** @return list<string> raderna i Personer-tabellen */
function flow_users_person_rows(int $tenant, string $url): array
{
    $rows = [];
    $dash = '<span class="login-miss">—</span>';
    $hidden = static fn (string $action): string => flow_csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    $me = strtolower(trim((string) (function_exists('flow_auth_user_email') ? flow_auth_user_email() : '')));
    // Egen rad får ingen knapp (serversidan nekar ändå).
    $del = static fn (int $id, string $mail): string => $me !== '' && strtolower($mail) === $me ? '' : '<form method="post" action="' . e($url) . '" style="display:inline">'
        . $hidden('user.delete') . '<input type="hidden" name="user" value="' . $id . '"><button class="btn-link" type="submit">Ta bort</button></form>';
    $seen = [];
    try {
        $accounts = flow_login_settings_roles_repo()?->accounts($tenant) ?? [];
    } catch (Throwable) {
        $accounts = [];
    }
    $shared = flow_admin_login_emails(); // enhetlig roll per konto (kund 1 före första sparningen: även de gamla admin-personernas adresser)
    foreach ($accounts as $a) {
        if (!$a['has_password']) {
            continue; // väntande konton ritas som «Väntar» nedan
        }
        $seen[(int) $a['id']] = true;
        $isAdmin = in_array($a['login_email'], $shared, true) || in_array($a['email'], $shared, true);
        $person = function_exists('flow_person_by_email') ? flow_person_by_email($a['login_email']) : null;
        $name = is_array($person) ? (string) ($person['name'] ?? '') : '';
        // Alla konton i alla kunder: roll per konto (user.role). Inget personregister behövs.
        $roleKey = $hidden('user.role') . '<input type="hidden" name="user" value="' . (int) $a['id'] . '">';
        $rows[] = '<tr><td>' . flow_users_person_cell($name, $a['login_email']) . '</td><td>'
            . '<form method="post" action="' . e($url) . '#roller" onchange="this.requestSubmit()">' . $roleKey
            . '<select class="u-select" name="role" aria-label="Roll för ' . e($a['login_email']) . '">'
            . '<option value="admin"' . ($isAdmin ? ' selected' : '') . '>Admin</option>'
            . '<option value="user"' . ($isAdmin ? '' : ' selected') . '>Användare</option></select>'
            . '<noscript><button class="btn-quiet" type="submit">Spara</button></noscript></form></td>'
            . '<td><span class="login-badge' . ($a['totp'] ? ' is-ok' : '') . '">' . ($a['totp'] ? 'På' : 'Av') . '</span></td>'
            . '<td>' . $dash . '</td><td><span class="login-badge is-ok">Aktiv</span></td><td>' . $del((int) $a['id'], $a['login_email']) . '</td></tr>';
    }
    try {
        $pending = flow_invite_repo()?->pendingAccounts($tenant) ?? [];
    } catch (Throwable) {
        $pending = [];
    }
    foreach ($pending as $p) {
        if (isset($seen[(int) $p['auth_user_id']])) {
            continue;
        }
        $rows[] = '<tr><td>' . flow_users_person_cell('', (string) $p['email']) . '</td><td>' . $dash . '</td><td>' . $dash . '</td><td>' . $dash
            . '</td><td><span class="login-badge is-warn">Väntar</span></td><td>'
            . '<form method="post" action="' . e($url) . '">' . $hidden('account.invite_resend')
            . '<input type="hidden" name="auth_user_id" value="' . (int) $p['auth_user_id'] . '">'
            . '<button class="btn-link" type="submit">' . e(flow_copy('Skicka igen', 'Skicka inbjudan igen')) . '</button></form> ' . $del((int) $p['auth_user_id'], (string) $p['email']) . '</td></tr>';
    }
    return $rows;
}

/** Tabellen Personer: en rad per e-postkonto (och väntande inbjudan) i kunden $tenant. */
function flow_users_person_table_html(int $tenant): string
{
    $rows = flow_users_person_rows($tenant, flow_url('index.php?p=inloggdiag'));
    require_once dirname(__DIR__) . '/ai/ai_flag.php'; // AI-medarbetaren: ritar bara när flaggan är på (annars oförändrad HTML)
    if (flow_ai_enabled($tenant)) {
        require_once dirname(__DIR__) . '/ai/AiUsersRow.php';
        $rows[] = flow_ai_users_row_html($tenant);
    }

    return '<div class="login-scroll"><table class="login-rows"><tr><th>Person</th><th>Roll</th><th>' . e(flow_copy('MFA', 'Tvåstegsverifiering')) . '</th><th>' . e(flow_copy('Inloggningar', 'Inloggning')) . '</th><th>Status</th><th>Åtgärd</th></tr>'
        . implode('', $rows) . '</table></div>';
}

/** Hela nedre delen för kunden $tenant. */
function flow_users_personer_html(int $tenant): string
{
    $url = flow_url('index.php?p=inloggdiag');

    return '<div id="roller" class="resp-page">' . flow_users_mfa_card_html($tenant)
        . '<div class="people-split"><section class="u-card"><div class="u-card-hd"><div><h2>Personer</h2>'
        . '<p class="u-lead">Alla konton och inbjudningar på ett ställe. Identiteten är e-postadressen.</p></div></div>'
        . flow_users_person_table_html($tenant) . '</section>'
        . flow_users_invite_side_html($url) . '</div></div>';
}
