<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/flow_only.php';
flow_deny_if_direct(__FILE__);

/**
 * Inloggning och roller per kund (sidan Användare, index.php?p=inloggdiag).
 *
 * - MFA-nivå: tenant_settings.mfa_policy = off (standard när raden saknas eller är ogiltig), admin eller all. Läses per kontots EGEN kund
 *   direkt ur databasen (före inloggningen finns ingen session och config-cachen gäller en annan kund).
 *   Går nivån inte att läsa gäller fail closed: all (utan MFA-nyckel blir det stängt, busy). Först ett försök att skapa tabellen (första start),
 *   så att normalfallet är en lyckad läsning. Bara en lyckad läsning utan rad eller med okänt värde ger off.
 * - Roll: enhetlig i alla kunder (även kund 1). Admin = inloggningsadressen står i kundens egen shared_login_emails, satt per konto här (user.role).
 *   Ingen separat person-roll. Kund 1 före första sparningen: de gamla admin_person_ids gäller som engångs-seed, och första user.role
 *   lägger in deras adresser i listan och sätter admin_roles_unified = 1 (ingen admin tappar rollen). Därefter styr kontots egen roll helt.
 * - Kunden kommer alltid från inloggningen, aldrig ur formuläret. SQL ligger i src/users/AccountRolesRepository.php och
 *   src/tenant_config/TenantConfigRepository.php.
 */

const FLOW_MFA_POLICIES = ['off' => 'Av', 'admin' => 'Krävs för admin', 'all' => 'Krävs för alla'];
const FLOW_MFA_POLICY_RANK = ['off' => 0, 'admin' => 1, 'all' => 2];

/**
 * Null när nivån får höjas, annars en text. Den handlande admin omfattas själv av den högre nivån och måste därför först ha bekräftad MFA,
 * annars låser höjningen ute admin. Kan den handlande inte avgöras (t.ex. gammal delad kod utan e-postkonto) nekas höjningen (fail closed).
 */
function flow_mfa_policy_raise_refusal(): ?string
{
    $cur = function_exists('flow_pwlogin_current_account') ? flow_pwlogin_current_account() : null;
    $acct = is_array($cur) && function_exists('flow_mfa_account') ? flow_mfa_account(flow_auth_tenant_id(), (int) $cur['id']) : null;
    if ($acct === null) {
        return 'Nivån kan inte höjas: vi kan inte avgöra vem som ändrar. Logga in med e-post och lösenord, sätt upp och bekräfta din egen tvåstegsverifiering under Inställningar, och försök igen.';
    }

    return $acct['totp_confirmed_at'] === null
        ? 'Nivån kan inte höjas förrän du själv har satt upp och bekräftat tvåstegsverifiering. Annars låser du ute dig själv. Sätt upp den under Inställningar och försök igen.'
        : null;
}

/** Steg 1 för tenant.mfa_policy: vem som måste registrera MFA, och att den som inte slutför inte kommer in. Steg 2 bär dold confirm=1 och CSRF. @param array{policy:string,current:string} $confirm */
function flow_mfa_policy_confirm_html(array $confirm, string $url): string
{
    $who = ['off' => 'Ingen måste registrera MFA. Den som redan har satt upp MFA får fortfarande frågan.',
        // Sänkning från «alla»: ingen ny registrering krävs av admin, så texten säger inte «måste registrera».
        'admin' => ($confirm['current'] ?? '') === 'all'
            ? 'Admin-konton omfattas av MFA-kravet. Övriga konton behöver inte längre registrera MFA, men den som redan har satt upp MFA får fortfarande frågan.'
            : 'Alla admin-konton måste registrera MFA vid nästa inloggning. Den som inte slutför registreringen kommer inte in förrän den är bekräftad.',
        'all' => 'Alla konton måste registrera MFA vid nästa inloggning. Den som inte slutför registreringen kommer inte in förrän den är bekräftad.'][$confirm['policy']] ?? '';

    return '<div class="u-card"><h2>Ändra MFA-nivå</h2><p>Ny nivå: <strong>' . e(FLOW_MFA_POLICIES[$confirm['policy']] ?? '') . '</strong> (nu: ' . e(FLOW_MFA_POLICIES[$confirm['current']] ?? '') . ').</p>'
        . '<p>' . e($who) . '</p>'
        . '<form method="post" action="' . e($url) . '">' . flow_csrf_field() . '<input type="hidden" name="action" value="tenant.mfa_policy">'
        . '<input type="hidden" name="mfa_policy" value="' . e($confirm['policy']) . '"><input type="hidden" name="confirm" value="1">'
        . '<button class="btn-prim" type="submit">Spara</button> <a href="' . e($url) . '#roller">Avbryt</a></form></div>';
}

function flow_login_settings_config_repo(): ?FlowTenantConfigRepository
{
    $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    require_once __DIR__ . '/tenant_config/TenantConfigRepository.php';

    return new FlowTenantConfigRepository($pdo);
}

/** 'off' | 'admin' | 'all' för kunden. Se filhuvudet för felfallet. */
function flow_mfa_policy(int $tenant): string
{
    $repo = flow_login_settings_config_repo();
    if ($repo === null) {
        return 'all';
    }
    try {
        try {
            $v = $repo->settingValue($tenant, 'mfa_policy');
        } catch (Throwable) {
            $repo->ensure(); // färsk installation: tabellen saknas ännu
            $v = $repo->settingValue($tenant, 'mfa_policy');
        }
    } catch (Throwable $e) {
        error_log('auth: MFA-nivån kunde inte läsas: ' . get_class($e));

        return 'all';
    }

    return in_array($v, ['admin', 'all'], true) ? $v : 'off';
}

/** Är kontot admin i sin egen kund (före inloggning, utan session)? Kan det inte avgöras räknas kontot som admin (fail closed). */
function flow_mfa_account_is_admin(array $acct): bool
{
    $tenant = (int) ($acct['tenant_id'] ?? 0);
    $emails = [];
    foreach ([$acct['login_email'] ?? '', $acct['email'] ?? ''] as $x) {
        $x = strtolower(trim((string) $x));
        if ($x !== '') {
            $emails[$x] = $x;
        }
    }
    try {
        $repo = flow_login_settings_config_repo();
        $row = $repo?->settingValue($tenant, 'shared_login_emails');
        $shared = is_string($row)
            ? flow_shared_login_emails_clean(explode(',', $row))
            : flow_shared_login_emails_clean(function_exists('flow_config') ? (flow_config()['shared_login_emails'] ?? null) : null);
        if (array_intersect($emails, $shared) !== []) {
            return true;
        }
        if ($tenant !== 1) {
            return false; // kund >= 2: bara kundens egen lista
        }
        if ($repo?->settingValue($tenant, 'admin_roles_unified') === '1') {
            return false; // kontoroller har tagit över: bara listan ovan
        }
        // Flow före första roll-sparningen: personregistret pekar ut JonathanL/SamL via adressen (engångs-seed).
        $ids = [];
        foreach (flow_tenant_config_seed_values()['people'] as $p) {
            if (isset($emails[strtolower(trim((string) ($p['email'] ?? '')))])) {
                $ids[] = (string) $p['id'];
            }
        }
        foreach ($ids as $id) {
            foreach (flow_admin_person_ids() as $adminId) {
                if ($id !== '' && strcasecmp($id, $adminId) === 0) {
                    return true;
                }
            }
        }

        return false;
    } catch (Throwable $e) {
        error_log('auth: admin-rollen kunde inte avgöras: ' . get_class($e));

        return true;
    }
}

/** Omfattas kontot av MFA-kravet i sin kund? */
function flow_mfa_required(array $acct): bool
{
    if (!empty($acct['service_account'])) {
        return false; // tjänstekonto (agentkontot ur delad kod): inget MFA-krav, flaggan sätts bara av kodflytten
    }

    return match (flow_mfa_policy((int) ($acct['tenant_id'] ?? 0))) {
        'all' => true,
        'admin' => flow_mfa_account_is_admin($acct),
        default => false,
    };
}

function flow_login_settings_roles_repo(): ?FlowAccountRolesRepository
{
    $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    require_once __DIR__ . '/users/AccountRolesRepository.php';

    return new FlowAccountRolesRepository($pdo);
}

/**
 * POST tenant.mfa_policy och user.role. $tenant är inloggningens kund (aldrig ur formuläret). Behörigheten avgör anroparen via $isAdmin.
 * tenant.mfa_policy går i två steg (som user.delete): utan confirm=1 sparas inget och svaret är 200 + 'confirm' (bekräftelsesidan);
 * en höjning nekas (409 + 'link' till uppsättningen) när den handlande admin själv saknar bekräftad MFA.
 *
 * @param array<string, mixed> $post
 * @return array{status:int,message:string,confirm?:array{policy:string,current:string},link?:string} 303 = klart (PRG), annars felkoden och en text
 */
function flow_login_settings_post(array $post, bool $csrfOk, bool $isAdmin, int $tenant): array
{
    if (!$isAdmin) {
        return ['status' => 403, 'message' => 'Bara admin.'];
    }
    if (!$csrfOk) {
        return ['status' => 419, 'message' => 'Ogiltig session. Ladda om sidan.'];
    }
    if ($tenant < 1) {
        return ['status' => 400, 'message' => 'Okänd kund.'];
    }
    $action = (string) ($post['action'] ?? '');
    try {
        if ($action === 'tenant.mfa_policy') {
            $policy = (string) ($post['mfa_policy'] ?? '');
            $repo = flow_login_settings_config_repo();
            if (!isset(FLOW_MFA_POLICIES[$policy])) {
                return ['status' => 400, 'message' => 'Ogiltig MFA-nivå.'];
            }
            if ($repo === null) {
                return ['status' => 503, 'message' => 'Kunde inte spara (ingen databas).'];
            }
            $current = flow_mfa_policy($tenant);
            if ($policy === $current) {
                return ['status' => 303, 'message' => ''];
            }
            $link = flow_url('index.php?p=installningar') . '#mfa';
            $refusal = FLOW_MFA_POLICY_RANK[$policy] > FLOW_MFA_POLICY_RANK[$current] ? flow_mfa_policy_raise_refusal() : null;
            if ($refusal !== null) {
                return ['status' => 409, 'message' => $refusal, 'link' => $link];
            }
            if ((string) ($post['confirm'] ?? '') !== '1') {
                return ['status' => 200, 'message' => '', 'confirm' => ['policy' => $policy, 'current' => $current]]; // steg 1: bekräftelsesidan
            }
            $repo->putSetting($tenant, 'mfa_policy', $policy);
        } elseif ($action === 'user.role') {
            $id = (string) ($post['user'] ?? '');
            $role = (string) ($post['role'] ?? '');
            if (!ctype_digit($id) || $id === '' || strlen($id) > 12 || !in_array($role, ['admin', 'user'], true)) {
                return ['status' => 400, 'message' => 'Ogiltigt val.'];
            }
            $repo = flow_login_settings_roles_repo();
            if ($repo === null) {
                return ['status' => 503, 'message' => 'Kunde inte spara (ingen databas).'];
            }
            $res = $repo->setAdmin($tenant, (int) $id, $role === 'admin', flow_login_settings_legacy_admin_emails($tenant));
            if ($res !== 'ok') {
                return match ($res) {
                    'missing' => ['status' => 404, 'message' => 'Kontot finns inte.'],
                    'last_admin' => ['status' => 409, 'message' => flow_copy('Kunden måste ha minst en admin som är ett riktigt konto. Gör först någon annan till admin.', 'Företaget måste ha minst en administratör som är ett riktigt konto. Gör först någon annan till administratör.')],
                    'full' => ['status' => 409, 'message' => flow_copy('Kundens adminlista är full.', 'Det finns inte plats för fler administratörer.')],
                    default => ['status' => 400, 'message' => 'Adressen kan inte göras till admin.'],
                };
            }
        } else {
            return ['status' => 400, 'message' => 'Okänd åtgärd.'];
        }
    } catch (Throwable $e) {
        error_log('auth: inloggningsinställningen kunde inte sparas: ' . get_class($e));

        return ['status' => 503, 'message' => 'Kunde inte spara. Försök igen strax.'];
    }
    if (function_exists('flow_tenant_config_reset')) {
        flow_tenant_config_reset(); // flow_shared_login_emails()/flow_is_admin() läser den nya listan direkt
    }

    return ['status' => 303, 'message' => ''];
}

/**
 * Kundens gamla admin-adresser (admin_person_ids → personens adress) som engångs-seed vid första user.role. Tom i kund >= 2 och när
 * kontoroller redan gäller. Läser kundens egna rader med $tenant (aldrig förfrågans), katalogen bara som reserv när raden saknas (kund 1).
 *
 * @return list<string>
 */
function flow_login_settings_legacy_admin_emails(int $tenant): array
{
    $repo = flow_login_settings_config_repo();
    if ($repo === null || $tenant !== 1 || $repo->settingValue($tenant, 'admin_roles_unified') === '1') {
        return [];
    }
    $ids = flow_admin_person_ids_parse($repo->settingValue($tenant, 'admin_person_ids'));
    if ($ids === []) {
        $ids = flow_admin_person_ids_catalog();
    }
    $ids = array_map('strtolower', $ids);
    $people = $repo->read($tenant)['people'];
    if ($people === []) {
        $people = array_filter(flow_people(), 'is_array');
    }
    $out = [];
    foreach ($people as $p) {
        $mail = flow_normalize_person_email((string) ($p['email'] ?? ''));
        if ($mail !== null && in_array(strtolower((string) ($p['id'] ?? '')), $ids, true)) {
            $out[$mail] = $mail;
        }
    }

    return array_values($out);
}

/** Sektionen «Inloggning och roller» på Användare. $tenant är inloggningens kund. */
function flow_login_settings_html(int $tenant): string
{
    $url = e(flow_url('index.php?p=inloggdiag')) . '#roller';
    $policy = flow_mfa_policy($tenant);
    $h = '<section id="roller"><h2>Inloggning och roller</h2>'
        . '<p>Tvåstegsverifiering (MFA) med autentiseringsapp är frivillig. Välj här vilka som måste använda den på app.example.com. Den som redan har satt upp MFA får alltid frågan.</p>'
        . '<form method="post" action="' . $url . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="tenant.mfa_policy"><p>';
    foreach (FLOW_MFA_POLICIES as $value => $label) {
        $h .= '<label><input type="radio" name="mfa_policy" value="' . e($value) . '"' . ($policy === $value ? ' checked' : '') . '> ' . e($label) . '</label> ';
    }
    $h .= '<button type="submit">Spara</button></p></form>';
    $repo = flow_login_settings_roles_repo();
    try {
        $accounts = $repo?->accounts($tenant) ?? [];
    } catch (Throwable) {
        $accounts = [];
    }
    $shared = flow_admin_login_emails();
    $h .= '<table class="login-rows"><tr><th>Konto</th><th>Roll</th><th>MFA</th></tr>';
    foreach ($accounts as $a) {
        $isAdmin = in_array($a['login_email'], $shared, true) || in_array($a['email'], $shared, true);
        $h .= '<tr><td>' . e($a['login_email']) . '</td><td><form method="post" action="' . $url . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="user.role"><input type="hidden" name="user" value="' . (int) $a['id'] . '">'
            . '<select name="role" aria-label="Roll för ' . e($a['login_email']) . '">'
            . '<option value="admin"' . ($isAdmin ? ' selected' : '') . '>Admin</option>'
            . '<option value="user"' . ($isAdmin ? '' : ' selected') . '>Användare</option></select> <button type="submit">Spara</button></form></td>'
            . '<td>' . ($a['totp'] ? 'På' : 'Av') . '</td></tr>';
    }

    return $h . '</table></section>';
}
