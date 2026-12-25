<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/flow_only.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/account_invite.php';
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/users/AccountInviteRepository.php';

/**
 * Bjud in en extra användare i en befintlig kund (inte tenant 1). Samma aktiveringslänk som för första admin
 * (src/account_invite.php: 48 timmar, engångs, bara SHA-256 i databasen, spärr per IP, alltid app.example.com),
 * men länken mejlas till den inbjudne. Inloggningsadressen är unik över alla kunder: är den tagen skapas inget och
 * inget mejl går. Den inbjudne får inget person-id. Under Användare hamnar hen aldrig i shared_login_emails (inte admin). Under Kunder
 * ($adminMode 'yes' = ikryssad Admin, 'auto' = kundens egen lista är tom) läggs adressen i kundens tenant_settings.shared_login_emails,
 * och bara den kundens: admin i kund ≥ 2 är den listan (#346), aldrig JonathanL/SamL.
 * Behörigheten avgör anroparen: src/users/UsersPage.php (admin i den egna kunden) och kunder/flowstack/TenantProvisionPage.php
 * (plattformsadmin under Kunder). Inga token, länkar eller adresser i loggen. SQL ligger i AccountInviteRepository.
 */

const FLOW_ACCOUNT_INVITE_TAKEN = 'E-postadressen används redan för inloggning. Välj en annan adress.';

/** Högst så många inbjudningslänkar (nya, omskick och kundens första länk) per kund och timme. Ersätter taktspärren som manual hoppar över. */
const FLOW_ACCOUNT_INVITE_HOURLY_MAX = 10;
/** Flowstack-kundens tenant: inbjudningar till andra kunder än Flow skickas i den kontexten, inte Flows. */
const FLOW_INVITE_FLOWSTACK_TENANT = 2;
const FLOW_ACCOUNT_INVITE_LIMITED = 'För många inbjudningar från kunden den senaste timmen (högst 10). Inget skapades och inget mejl gick. Försök igen om en stund.';

/**
 * Nytt konto i kunden plus mejlad aktiveringslänk.
 *
 * @param 'none'|'yes'|'auto' $adminMode Bara plattformsadmins väg under Kunder skickar något annat än 'none'.
 * @return array<string, mixed> ok, errors, och vid ok: email, admin, sent, invite_url (bara när mejlet inte gick iväg)
 */
function flow_account_invite_add(int $tenant, string $email, string $name = '', string $adminMode = 'none'): array
{
    $result = ['ok' => false, 'errors' => []];
    $adminMode = in_array($adminMode, ['yes', 'auto'], true) ? $adminMode : 'none';
    $email = strtolower(trim($email));
    $name = trim($name);
    $login = flow_pwlogin_email($email);
    if ($login === '') {
        $result['errors'][] = 'E-postadressen är ogiltig.';
    }
    if (mb_strlen($name) > 120 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
        $result['errors'][] = flow_copy('Namnet får ha högst 120 tecken och inga styrtecken.', 'Namnet får ha högst 120 tecken och inte innehålla konstiga tecken.');
    }
    $repo = $result['errors'] === [] ? flow_account_invite_repo($result) : null;
    $now = flow_auth_now();
    if ($repo === null || !flow_account_invite_under_limit($repo, $tenant, $now, $result)) {
        return $result;
    }
    // Kontot måste ha en hash för kakbindningen (fp). Hemligheten slumpas och visas aldrig: ingen kod att logga in med.
    $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    $invite = flow_invite_new_token();
    try {
        $res = $repo->emailTaken($login) ? ['state' => 'taken'] : $repo->addUser($tenant, [
            'email' => $email,
            'label' => $name !== '' ? $name : explode('@', $email)[0],
            'hash' => $hash,
            'fp' => substr(hash('sha256', $hash), 0, 16),
            'login_email' => $login,
            'token_hash' => $invite['hash'],
            'expires_at' => flow_pwlogin_sql_time($now + FLOW_INVITE_TTL),
            'now' => flow_pwlogin_sql_time($now),
            'prune_before' => flow_pwlogin_sql_time($now - 7 * 86400),
        ], $adminMode);
    } catch (Throwable $e) {
        error_log('auth: inbjudan kunde inte sparas: ' . get_class($e));
        $result['errors'][] = 'Kunde inte skapa inbjudan. Inget skapades. Försök igen strax.';

        return $result;
    }
    if ($res['state'] !== 'ok') {
        $result['errors'][] = match ($res['state']) {
            'taken' => FLOW_ACCOUNT_INVITE_TAKEN,
            'admin_full' => flow_copy('Kundens adminlista är full. Inget skapades.', 'Det finns inte plats för fler administratörer. Inget skapades.'),
            'admin_invalid' => flow_copy('Adressen kan inte göras till admin (den innehåller tecken som inte får finnas i adminlistan). Inget skapades.', 'Adressen kan inte göras till administratör. Inget skapades.'),
            default => 'Kunden finns inte eller är inte aktiv. Inget skapades.',
        };

        return $result;
    }
    $result['admin'] = !empty($res['admin']);
    if ($result['admin'] && function_exists('flow_tenant_config_reset')) {
        flow_tenant_config_reset(); // flow_shared_login_emails()/flow_is_admin() läser kundens nya lista direkt
    }

    return flow_account_invite_deliver($result, $login, $invite['token'], $tenant);
}

/**
 * «Skicka inbjudan igen» för ett konto i kunden som ännu saknar lösenord. Tidigare länkar slutar gälla.
 *
 * @return array<string, mixed> som flow_account_invite_add, plus resend
 */
function flow_account_invite_resend(int $tenant, int $userId): array
{
    $result = ['ok' => false, 'errors' => [], 'resend' => true];
    $repo = flow_account_invite_repo($result);
    $now = flow_auth_now();
    if ($repo === null || !flow_account_invite_under_limit($repo, $tenant, $now, $result)) {
        return $result;
    }
    $invite = flow_invite_new_token();
    try {
        $res = $repo->reissue($tenant, $invite['hash'], flow_pwlogin_sql_time($now + FLOW_INVITE_TTL), flow_pwlogin_sql_time($now), flow_pwlogin_sql_time($now - 7 * 86400), 'flow_pwlogin_email', $userId);
    } catch (Throwable $e) {
        error_log('auth: ny inbjudan kunde inte sparas: ' . get_class($e));
        $result['errors'][] = 'Kunde inte skapa en ny länk. Försök igen strax.';

        return $result;
    }
    $msg = match ($res['state']) {
        'ok' => null,
        'has_password' => 'Kontot har redan lösenord. Använd «Glömt lösenordet?» på app.example.com.',
        'taken' => 'Kontots e-postadress används redan för inloggning av ett annat konto.',
        default => 'Kontot finns inte i kunden.',
    };
    if ($msg !== null) {
        $result['errors'][] = $msg . ' Ingen ny länk skapades.';

        return $result;
    }

    return flow_account_invite_deliver($result, (string) ($res['email'] ?? ''), $invite['token'], $tenant);
}

/** @param array<string, mixed> $result Fylls med felet när något saknas. */
function flow_account_invite_repo(array &$result): ?FlowAccountInviteRepository
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        $result['errors'][] = 'tenant_mode är av. Inget skapades.';

        return null;
    }
    $repo = flow_invite_repo();
    if ($repo === null || !$repo->ready()) {
        $result['errors'][] = flow_copy('Tabeller saknas. Inget skapades.', 'Något gick fel. Inget skapades. Försök igen senare.');

        return null;
    }

    return $repo;
}

/**
 * Taket per kund, före konto, länk och mejl. Bara kundens id i uppslaget. Kan inte räkna: avvisas (stängt vid fel).
 * shortcut: samtidiga anrop kan gå några över taket (räkningen ligger utanför transaktionen), räcker som broms mot massutskick.
 *
 * @param array<string, mixed> $result Fylls med felet när taket är nått.
 */
function flow_account_invite_under_limit(FlowAccountInviteRepository $repo, int $tenant, int $now, array &$result): bool
{
    try {
        $n = $repo->countCreatedSince($tenant, flow_pwlogin_sql_time($now - 3600));
    } catch (Throwable $e) {
        error_log('auth: inbjudningstaket kunde inte läsas: ' . get_class($e));
        $result['errors'][] = 'Kunde inte skapa inbjudan. Inget skapades. Försök igen strax.';

        return false;
    }
    if ($n >= FLOW_ACCOUNT_INVITE_HOURLY_MAX) {
        error_log('auth: inbjudningstaket nått för kund ' . $tenant);
        $result['errors'][] = FLOW_ACCOUNT_INVITE_LIMITED;

        return false;
    }

    return true;
}

/**
 * Mejlar länken efter att raderna sparats. Gick mejlet iväg visas ingen länk; annars en gång, för att kopieras.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function flow_account_invite_deliver(array $result, string $to, string $token, int $tenant = 0): array
{
    $result['ok'] = true;
    $result['email'] = $to;
    $result['sent'] = flow_account_invite_send_mail($to, $token, $tenant);
    if (!$result['sent']) {
        $result['invite_url'] = flow_invite_url($token, $tenant);
    }

    return $result;
}

/**
 * Inbjudningsmejlet. Systemmejl som en admin just klickat fram, inte ett automatiskt kundutskick:
 * guard_mode=manual eftersom auto kan köas av spärren (ett automatiskt mejl per fem minuter) och ett köat graph_only-mejl
 * skickas aldrig. manual går fortfarande genom flow_send_guard_gate (dubblettkoll, liggare); spärren kringgås inte.
 * graph_only: ny kod skickar systemmejl via Microsoft Graph, och länken ska inte sparas i Help Scout, kön eller Skickat.
 * Avsändare: Flow (tenant 1) skickar som förut, i Flows egen kontext. Alla andra kunder (Flowstack, demo, gäster) får From
 * «Flowstack» som from_name (och kontakt@ plus märkets domain_label som from_email när tenanten äger brevlådan) och skickas i Flowstacks kontext (tenant 2), aldrig från Flows bolag
 * och aldrig från en gästkunds ofullständiga mejlinställningar.
 * Namn och domän i ämne och text kommer från märket för kunden som inbjudan gäller ($tenant, flow_brand_for_tenant),
 * inte från den som klickar. Utan $tenant (0): Flowstack. Parentesen visar värden som länken
 * (flow_invite_url) pekar på (kundens egen värd med serves_web=1, annars delade värden), inte märkets domain_label.
 */
function flow_account_invite_send_mail(string $to, string $token, int $tenant = 0): bool
{
    $brand = flow_brand_for_tenant($tenant);
    // Namnet följer märket; parentesen är värden länken pekar på (kundens egen värd med serves_web=1, annars delade värden). Slås upp före flow_tenant_enter.
    $linkHost = flow_account_link_host($tenant);
    $who = $brand['name'] . ' (' . ($linkHost ?? flow_primary_public_host()) . ')';
    $inviteUrl = flow_invite_url($token, $tenant);
    $text = "Hej!\n\nDu är inbjuden till " . $who . ".\n\n"
        . "Öppna länken inom 48 timmar, välj ett lösenord. Om tvåstegsverifiering krävs för ditt konto ställer du in den direkt efter:\n" . $inviteUrl . "\n\n"
        . "Länken fungerar en gång. Har du inte väntat dig mejlet kan du strunta i det.\n";
    // En riktig <a href>: rå länktext i HTML-kroppen auto-länkas av mejlklienter, ibland med &amp; kvar i queryn.
    $url = htmlspecialchars($inviteUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<p>Hej!</p><p>Du är inbjuden till ' . htmlspecialchars($who, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '.</p>'
        . '<p>Öppna länken inom 48 timmar, välj ett lösenord. Om tvåstegsverifiering krävs för ditt konto ställer du in den direkt efter:<br><a href="' . $url . '">' . $url . '</a></p>'
        . '<p>Länken fungerar en gång. Har du inte väntat dig mejlet kan du strunta i det.</p>';

    return flow_platform_mail_send([
        'to' => $to,
        'subject' => 'Inbjudan till ' . $brand['name'],
        'text' => $text,
        'html' => $html,
        'job_type' => 'account_invite',
        'tags' => ['systemmejl'],
        'guard_template' => 'account_invite',
        'guard_mode' => 'manual',
        'guard_via' => 'manual',
        'guard_actor' => 'admin:account_invite',
        'graph_only' => true,
    ], $tenant, 'inbjudningsmejlet');
}

/**
 * Skickar ett systemmejl i plattformens kontext: Flow (tenant 1) som förut, alla andra i Flowstacks (tenant 2) med From «Flowstack»
 * (och kontakt@ plus märkets domain_label som from_email när tenanten äger brevlådan). Gemensamt för inbjudan och självregistreringen
 * (src/signup.php). Spärren (src/send_guard*) anropas av flow_system_mail_send, en gång, och kringgås inte. Utan kö: ett köat
 * graph_only-mejl skickas aldrig, så queued räknas som misslyckat. Loggar bara $label, aldrig adress, ämne eller text.
 *
 * @param array<string, mixed> $opts Alternativ till flow_system_mail_send (to, subject, text, html, guard_* ...).
 * @param int $tenant 1 = Flow, annars Flowstack.
 */
function flow_platform_mail_send(array $opts, int $tenant = 0, string $label = 'systemmejlet'): bool
{
    if (function_exists('flow_bootstrap_load_files') && function_exists('flow_bootstrap_legacy_files')) {
        flow_bootstrap_load_files(flow_bootstrap_legacy_files());
    }
    if (!function_exists('flow_system_mail_send')) {
        require_once __DIR__ . '/system_mail.php';
    }
    // Flowstack är plattformens eget märke och tenant 2 (Kund 2 i planen «tre lager», seedad i alla miljöer).
    $flow = flow_brand_builtin(0);
    $ctx = $tenant === 1 ? 1 : FLOW_INVITE_FLOWSTACK_TENANT;
    $send = static function () use ($opts, $tenant, $flow): array {
        if ($tenant !== 1) {
            $opts['from_name'] = $flow['name'];
            $want = 'kontakt@' . $flow['domain_label'];
            // Graph skickar bara från en brevlåda som tenanten äger (flow_system_mail_graph): saknas den används tenantens egen.
            if (function_exists('flow_graph_mailboxes') && in_array($want, array_map('strtolower', array_map('strval', array_values(flow_graph_mailboxes()))), true)) {
                $opts['from_email'] = $want;
            }
        }

        return flow_system_mail_send($opts);
    };
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once __DIR__ . '/tenant.php';
    }
    try {
        $res = function_exists('flow_tenant_mode') && flow_tenant_mode() && flow_tenant_id() !== $ctx
            ? flow_tenant_enter($ctx, $send)
            : $send();
    } catch (Throwable $e) {
        error_log('auth: ' . $label . ' gick inte iväg: ' . get_class($e));

        return false;
    }
    if (empty($res['ok']) || !empty($res['queued'])) {
        error_log('auth: ' . $label . ' gick inte iväg');

        return false;
    }

    return true;
}

/**
 * Svaret efter bjud in eller skicka igen. Escapat. Länken bara när mejlet inte gick iväg.
 *
 * @param array<string, mixed> $r
 */
function flow_account_invite_flash_html(array $r): string
{
    if (empty($r['ok'])) {
        $h = '';
        foreach ((array) ($r['errors'] ?? []) as $err) {
            $h .= '<p class="flash" role="alert">' . e((string) $err) . '</p>';
        }

        return $h;
    }
    $email = e((string) ($r['email'] ?? ''));
    if (!empty($r['sent'])) {
        return '<div class="flash" role="status"><p><strong>' . (!empty($r['resend']) ? 'Ny inbjudan skickad' : 'Inbjudan skickad') . '</strong> till ' . $email
            . (!empty($r['admin']) ? ' (admin i kunden)' : '') . '. Länken gäller i 48 timmar och fungerar en gång.' . (!empty($r['resend']) ? ' Tidigare länkar gäller inte längre.' : '') . '</p></div>';
    }

    return '<div class="flash" role="alert"><p><strong>Inbjudningsmejlet gick inte iväg</strong> till ' . $email . (!empty($r['admin']) ? ' (admin i kunden)' : '') . '. Kontot väntar på aktivering.</p>'
        . '<p><strong>Aktiveringslänk, visas bara den här gången:</strong> <code>' . e((string) ($r['invite_url'] ?? '')) . '</code></p>'
        . '<p>Kopiera den och ge den till mottagaren, eller välj «Skicka inbjudan igen» senare. Den gäller i 48 timmar och fungerar en gång.</p></div>';
}

/**
 * Formuläret «Bjud in användare» och kontona som väntar på aktivering, med «Skicka inbjudan igen».
 * $tenantField: Kunder skickar med tenant_id; under Användare tas kunden från inloggningen.
 * $adminChoice: kryssrutan «Admin» bara under Kunder (plattformsadmin); under Användare finns den inte och ett admin-fält i posten ignoreras.
 */
function flow_account_invite_section_html(int $tenant, string $url, string $inviteAction, string $resendAction, bool $tenantField, bool $adminChoice = false): string
{
    $hidden = static fn (string $action): string => flow_csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">'
        . ($tenantField ? '<input type="hidden" name="tenant_id" value="' . $tenant . '">' : '');
    $h = '<form method="post" action="' . e($url) . '" autocomplete="off">' . $hidden($inviteAction)
        . '<label>E-post <input type="email" name="email" required maxlength="191"></label> '
        . '<label>Namn (valfritt) <input name="name" maxlength="120"></label> '
        . ($adminChoice ? '<label><input type="checkbox" name="admin" value="1"> ' . e(flow_copy('Admin i kunden', 'Administratör')) . '</label> ' : '')
        . '<button class="btn" type="submit">Bjud in</button></form>';
    $pending = flow_invite_repo()?->pendingAccounts($tenant) ?? [];
    if ($pending !== []) {
        $h .= '<p class="ink-muted">Väntar på aktivering:</p><ul>';
        foreach ($pending as $p) {
            $h .= '<li>' . e($p['email']) . ' <form method="post" action="' . e($url) . '" style="display:inline">' . $hidden($resendAction)
                . '<input type="hidden" name="auth_user_id" value="' . (int) $p['auth_user_id'] . '">'
                . '<button class="btn" type="submit">Skicka inbjudan igen</button></form></li>';
        }
        $h .= '</ul>';
    }

    return $h;
}

/**
 * POST under Användare: bara den egna kunden (kunden från inloggningen), aldrig tenant_id ur formuläret.
 *
 * @param array<string, mixed> $post
 * @return array<string, mixed>
 */
function flow_account_invite_handle_post(array $post, bool $csrfOk, bool $allowed, int $tenant): array
{
    $resend = (string) ($post['action'] ?? '') === 'account.invite_resend';
    if (!$csrfOk || !$allowed) {
        return ['ok' => false, 'errors' => ['Kunde inte skicka inbjudan. Ladda om sidan och försök igen.'], 'resend' => $resend];
    }
    return $resend
        ? flow_account_invite_resend($tenant, (int) ($post['auth_user_id'] ?? 0))
        : flow_account_invite_add($tenant, (string) ($post['email'] ?? ''), (string) ($post['name'] ?? ''));
}
