<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/flow_only.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/login_settings.php';

/**
 * user.delete: radera ett konto permanent (två steg: bekräftelse, sedan radering). All SQL i src/users/AccountRolesRepository.php::deleteAccount.
 * Användare-vägen (flow_account_delete_handle_post) tar kunden från inloggningen och läser aldrig tenant_id ur formuläret.
 * Kunder-vägen (flow_account_delete_platform_post) läser tenant_id först när flow_is_platform_admin() är sant.
 * Loggen har kund och konto-id, aldrig adress.
 */

/** @return array{ok:bool,status:int,message:string,confirm:?array{user:int,email:string}} */
function flow_account_delete_result(bool $ok, int $status, string $message, ?array $confirm = null): array
{
    return ['ok' => $ok, 'status' => $status, 'message' => $message, 'confirm' => $confirm];
}

/** Bekräftelsesidans innehåll (Användare). Adressen escapas, steg 2 bär dold confirm=1 och CSRF-fält. @param array{user:int,email:string} $confirm */
function flow_account_delete_confirm_html(array $confirm, string $url): string
{
    return '<div class="u-card"><h2>Ta bort konto</h2><p>' . flow_copy('Radera kontot <strong>', 'Ta bort kontot <strong>') . e($confirm['email'])
        . flow_copy('</strong> permanent?', '</strong> för alltid?') . ' Åtgärden kan inte ångras och kontot loggas ut överallt.</p>'
        . '<form method="post" action="' . e($url) . '">' . flow_csrf_field() . '<input type="hidden" name="action" value="user.delete">'
        . '<input type="hidden" name="user" value="' . (int) $confirm['user'] . '"><input type="hidden" name="confirm" value="1">'
        . '<button class="btn-prim" type="submit">Ta bort permanent</button> <a href="' . e($url) . '#roller">Avbryt</a></form></div>';
}

/**
 * @param array<string, mixed> $post user (konto-id) och confirm=1 för steg 2
 * @return array{ok:bool,status:int,message:string,confirm:?array{user:int,email:string}} 200 + confirm = visa bekräftelse, 303 = raderat
 */
function flow_account_delete_run(int $tenant, array $post, ?string $callerEmail, int $callerTenant): array
{
    $id = (string) ($post['user'] ?? '');
    if ($tenant < 1 || !ctype_digit($id) || strlen($id) > 12 || (int) $id < 1) {
        return flow_account_delete_result(false, 400, 'Ogiltigt val.');
    }
    $userId = (int) $id;
    $confirmed = (string) ($post['confirm'] ?? '') === '1';
    try {
        $repo = flow_login_settings_roles_repo();
        if ($repo === null) {
            return flow_account_delete_result(false, 503, flow_copy('Kunde inte radera (ingen databas).', 'Kunde inte ta bort kontot (ingen databas).'));
        }
        $res = $repo->deleteAccount($tenant, $userId, $callerEmail, $callerTenant, flow_platform_admin_list(), !$confirmed);
        if ($res === 'ok' && !$confirmed) {
            $acct = $repo->accountFor($tenant, $userId);

            return flow_account_delete_result(true, 200, '', ['user' => $userId, 'email' => (string) ($acct['login_email'] ?? '') !== '' ? $acct['login_email'] : (string) ($acct['email'] ?? '')]);
        }
    } catch (Throwable $e) {
        error_log('auth: kontot kunde inte raderas: ' . get_class($e));

        return flow_account_delete_result(false, 503, flow_copy('Kunde inte radera. Inget raderades. Försök igen strax.', 'Kunde inte ta bort kontot. Inget togs bort. Försök igen strax.'));
    }
    if ($res !== 'ok') {
        return match ($res) {
            'missing' => flow_account_delete_result(false, 404, 'Kontot finns inte.'),
            'self' => flow_account_delete_result(false, 409, flow_copy('Du kan inte radera ditt eget konto.', 'Du kan inte ta bort ditt eget konto.')),
            'last_admin' => flow_account_delete_result(false, 409, flow_copy('Kunden måste ha minst en admin som är ett riktigt konto. Gör först någon annan till admin.', 'Företaget måste ha minst en administratör som är ett riktigt konto. Gör först någon annan till administratör.')),
            'service_account' => flow_account_delete_result(false, 409, flow_copy('Kontot är ett tjänstekonto och kan inte raderas här.', 'Kontot är ett tjänstekonto och kan inte tas bort här.')),
            'platform_admin' => flow_account_delete_result(false, 409, flow_copy('Kontot är plattformsadmin och kan inte raderas här.', 'Det här kontot kan inte tas bort här. Kontakta supporten.')),
            default => flow_account_delete_result(false, 409, flow_copy('Kontot är admin via personregistret och kan inte raderas här.', 'Kontot är administratör via personregistret och kan inte tas bort här.')),
        };
    }
    if (function_exists('flow_tenant_config_reset')) {
        flow_tenant_config_reset(); // flow_shared_login_emails()/flow_is_admin() läser den nya listan direkt
    }
    error_log('auth: konto raderat (tenant ' . $tenant . ', konto ' . $userId . ')');

    return flow_account_delete_result(true, 303, 'Kontot togs bort.');
}

/** Användare: $tenant är inloggningens kund. Behörigheten (admin) avgör anroparen via $allowed. */
function flow_account_delete_handle_post(array $post, bool $csrfOk, bool $allowed, int $tenant, ?string $callerEmail = null): array
{
    if (!$allowed) {
        return flow_account_delete_result(false, 403, flow_copy('Bara admin.', 'Bara administratörer kan göra det.'));
    }
    if (!$csrfOk) {
        return flow_account_delete_result(false, 419, 'Ogiltig session. Ladda om sidan.');
    }

    return flow_account_delete_run($tenant, $post, $callerEmail ?? (function_exists('flow_auth_user_email') ? flow_auth_user_email() : null), $tenant);
}

/** Kunder: bara plattformsadmin. tenant_id ur formuläret läses först efter gaten. */
function flow_account_delete_platform_post(array $post, bool $csrfOk, bool $allowed): array
{
    $deny = static fn (int $status, string $msg): array => flow_account_delete_result(false, $status, $msg) + ['user_delete' => true];
    if (!$allowed || !flow_is_platform_admin()) {
        return $deny(403, flow_copy('Bara plattformsadmin.', 'Det här kan inte göras här. Kontakta supporten.'));
    }
    if (!$csrfOk) {
        return $deny(419, 'Ogiltig session. Ladda om sidan.');
    }
    $t = (string) ($post['tenant_id'] ?? '');
    if (!ctype_digit($t) || strlen($t) > 9 || (int) $t < 1) {
        return $deny(400, 'Ogiltig kund.');
    }
    $res = flow_account_delete_run((int) $t, $post, function_exists('flow_auth_user_email') ? flow_auth_user_email() : null, flow_auth_tenant_id());

    return $res + ['user_delete' => true, 'tenant_id' => (int) $t];
}
