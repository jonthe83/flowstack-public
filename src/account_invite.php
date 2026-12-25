<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/password_login.php';

/**
 * Aktiveringslänk för ett nytt konto (en ny kunds första admin) på app.example.com.
 *
 * - Skapas när plattformsadmin skapar kunden i Kunder (eller med «Ny aktiveringslänk»). Länken visas för admin en gång
 *   och skickas aldrig med mejl. Bara SHA-256 av token sparas (auth_account_invites), 48 timmar, engångs.
 * - Länken pekar på kundens egen värd när den har serves_web=1 (flow_account_link_host), annars på den delade värden (flow_primary_public_host());
 *   aldrig på förfrågans värd. En kundvärd löser bara in sin egen kunds länkar (flow_flow_tenant_ok).
 * - Honoreras bara i grinden för e-postinloggning (flow_pwlogin_gate). På en värd med kampanjkod når förfrågan aldrig hit.
 * - Mottagaren sätter lösenord (samma regler som annars), token förbrukas och övriga länkar slutar gälla i samma
 *   transaktion. Därefter tvingad TOTP-registrering (src/mfa.php). Ingen kaka före bekräftad TOTP.
 * - Fel länk, utgången, använd eller konto som redan har lösenord ger samma svar. Mjuk spärr per IP (invite: + HMAC).
 * Inga token, lösenord eller adresser i loggen. SQL ligger i src/users/AccountInviteRepository.php.
 */

const FLOW_INVITE_TTL = 172800;
const FLOW_INVITE_FREE = 5;
const FLOW_INVITE_BAD_LINK = 'Länken är ogiltig eller har gått ut. Be den som skapade kontot om en ny länk.';

/**
 * Länken mottagaren öppnar. Kundens egen värd när kunden ($tenant > 1) har serves_web=1 (flow_account_link_host),
 * annars den delade värden som förut (utan $tenant, tenant 1 och kunder utan egen webb).
 */
function flow_invite_url(string $token, int $tenant = 0): string
{
    $host = flow_account_link_host($tenant) ?? flow_primary_public_host();

    return 'https://' . $host . '/index.php?login=aktivera&token=' . rawurlencode($token);
}

/** @return array{token:string,hash:string} Klartext bara i minnet; hashen sparas. */
function flow_invite_new_token(): array
{
    $token = bin2hex(random_bytes(32));

    return ['token' => $token, 'hash' => hash('sha256', $token)];
}

function flow_invite_repo(): ?FlowAccountInviteRepository
{
    $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    require_once __DIR__ . '/users/AccountInviteRepository.php';

    return new FlowAccountInviteRepository($pdo);
}

/** @return array{auth_user_id:int,tenant_id:int,email:string,login_email:string}|null */
function flow_invite_row(string $token, ?int $now = null): ?array
{
    if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
        return null;
    }
    try {
        $row = flow_invite_repo()?->find(hash('sha256', $token), flow_pwlogin_sql_time($now ?? flow_auth_now()));
    } catch (Throwable) {
        return null;
    }

    return $row !== null && flow_flow_tenant_ok($row['tenant_id']) ? $row : null;
}

/**
 * Sätter lösenordet från länken. Token förbrukas.
 *
 * @return array{ok:bool,error:?string,bad_link?:bool,row?:array{id:int,tenant_id:int}}
 */
function flow_invite_activate(string $token, string $password, string $confirm, ?int $now = null): array
{
    $now = $now ?? flow_auth_now();
    $row = flow_invite_row($token, $now);
    if ($row === null) {
        return ['ok' => false, 'error' => FLOW_INVITE_BAD_LINK, 'bad_link' => true];
    }
    $error = flow_pwlogin_password_error($password, $confirm);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error];
    }
    $email = $row['login_email'] !== '' ? $row['login_email'] : flow_pwlogin_email($row['email']);
    $done = false;
    if ($email !== '') {
        try {
            $done = (bool) flow_invite_repo()?->consume(hash('sha256', $token), $row['auth_user_id'], $row['tenant_id'], $email, password_hash($password, PASSWORD_DEFAULT), flow_pwlogin_sql_time($now));
        } catch (Throwable $e) {
            error_log('auth: aktiveringen kunde inte sparas: ' . get_class($e));
        }
    }
    if (!$done) {
        return ['ok' => false, 'error' => FLOW_INVITE_BAD_LINK, 'bad_link' => true];
    }

    return ['ok' => true, 'error' => null, 'row' => ['id' => $row['auth_user_id'], 'tenant_id' => $row['tenant_id']]];
}

/** Spärrnyckeln: bara en HMAC av IP-adressen, aldrig token. */
function flow_invite_throttle_key(string $ip): string
{
    return flow_pwlogin_key('invite', $ip);
}

/** Formuläret, eller bara felet när $token är tomt. */
function flow_invite_html(string $token, ?string $error = null): string
{
    if (!function_exists('flow_error_html')) {
        require_once __DIR__ . '/layout.php';
    }
    if (!function_exists('flow_login_head')) {
        require_once __DIR__ . '/password_login.php';
    }
    $h = '<div class="login-box"><div class="card-text">' . flow_login_head('Aktivera kontot') . flow_error_html($error);
    if ($token === '') {
        return $h . '<p><a href="' . e(flow_url('index.php')) . '">Till inloggningen</a></p></div></div>';
    }

    return $h . '<p>Välj ett lösenord för ditt konto. Om tvåstegsverifiering är på för ditt konto ställer du sedan in den med en autentiseringsapp.</p>'
        . '<form method="post" action="' . e(flow_url('index.php?login=aktivera')) . '" autocomplete="off">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="account_activate">'
        . '<input type="hidden" name="token" value="' . e($token) . '">'
        . '<label class="login-label" for="password">Lösenord (minst ' . FLOW_PWLOGIN_MIN . ' tecken)</label>'
        . '<input id="password" type="password" name="password" minlength="' . FLOW_PWLOGIN_MIN . '" autocomplete="new-password" required>'
        . '<label class="login-label" for="password2">Bekräfta lösenordet</label>'
        . '<input id="password2" type="password" name="password2" minlength="' . FLOW_PWLOGIN_MIN . '" autocomplete="new-password" required>'
        . '<button type="submit">Spara lösenord</button></form></div></div>';
}

/**
 * Inloggad session + aktiveringslänk på en värd som tar emot kontoflöden: den här webbläsarens session avslutas så att
 * förfrågan når aktiveringen (flow_pwlogin_gate -> flow_invite_gate) i stället för appen. Rör ingenting när länken inte
 * godkänns just nu (ogiltig, utgången, förbrukad, spärrad, POST utan CSRF): en länk kan inte användas för att logga ut någon.
 * Mild utloggning (kodens gräns höjs inte): en öppnad länk ska inte slå ut användarens övriga webbläsare. Spärren läses, räknas inte.
 */
function flow_invite_replace_session(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    $isPost = $method === 'POST' && ($_POST['action'] ?? '') === 'account_activate';
    if (!($isPost || ($method === 'GET' && ($_GET['login'] ?? '') === 'aktivera')) || !flow_auth_ok() || !flow_host_accepts_account_flows()) {
        return;
    }
    if ($isPost && !flow_csrf_ok()) {
        return; // CSRF före utloggningen; sessionens token (utan flow_-prefix) består efter den, så en riktig POST ger inte 419
    }
    $token = (string) ($isPost ? ($_POST['token'] ?? '') : ($_GET['token'] ?? ''));
    if (!$isPost && $token === '') {
        $token = (string) ($_GET['amp;token'] ?? ''); // som i flow_invite_gate
    }
    $now = flow_auth_now();
    $wait = (int) flow_auth_throttle_state(flow_invite_throttle_key(flow_auth_client_ip()), $now)['wait'];
    if ($wait > 0 || flow_auth_throttle_unavailable() || flow_invite_row($token, $now) === null) {
        return;
    }
    flow_auth_logout(false);
    // Tenanten bestäms om utan kakan (delad värd: preliminärt val), så kvarvarande kund eller demo inte styr aktiveringssidan.
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        flow_tenant_reset();
        flow_tenant_switch_reset();
        flow_auth_tenant_flush();
        if (function_exists('flow_demo_open_reset')) {
            flow_demo_open_reset();
        }
        flow_tenant_boot();
    }
}

/** Aktiveringen i grinden för e-postinloggning (GET ?login=aktivera, POST account_activate). Avslutar alltid förfrågan. */
function flow_invite_gate(string $post): never
{
    $isPost = $post === 'account_activate';
    $token = (string) ($isPost ? ($_POST['token'] ?? '') : ($_GET['token'] ?? ''));
    if (!$isPost && $token === '') {
        // Mejlklient som lämnat &amp; okodat i länken: PHP läser det som amp;token. Valideras som vanligt nedan.
        $token = (string) ($_GET['amp;token'] ?? '');
    }
    $now = flow_auth_now();
    $status = 200;
    $error = null;
    $show = '';
    $key = flow_invite_throttle_key(flow_auth_client_ip());
    $wait = (int) flow_auth_throttle_state($key, $now)['wait'];
    if ($isPost && !flow_csrf_ok()) {
        $error = 'Ogiltig session. Ladda om sidan.';
        $status = 419;
    } elseif (flow_auth_throttle_unavailable()) {
        $error = FLOW_PWLOGIN_BUSY;
        $status = 503;
    } elseif ($wait > 0) {
        $error = flow_pwlogin_wait_text($wait);
        $status = 429;
    } elseif (!$isPost) {
        if (flow_invite_row($token, $now) === null) {
            flow_pwlogin_soft_fail($key, FLOW_INVITE_FREE, $now);
            $error = FLOW_INVITE_BAD_LINK;
            $status = 404;
        } else {
            $show = $token;
        }
    } else {
        $done = flow_invite_activate($token, (string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''), $now);
        if (!empty($done['ok']) && is_array($done['row'] ?? null)) {
            // Samma regel som efter lösenordsinloggningen: TOTP-steg när kontot omfattas av kundens krav, annars inne direkt.
            $mfa = flow_mfa_begin($done['row'], $now);
            if ($mfa === 'pending') {
                flow_redirect(flow_url('index.php?login=mfa'), 303);
            }
            $to = $mfa === 'none' ? flow_mfa_login_direct($done['row']) : null;
            if ($to !== null) {
                flow_login_redirect_after_post($to);
            }
            http_response_code(503);
            flow_pwlogin_render('login', $mfa === 'none' ? FLOW_PWLOGIN_BUSY : FLOW_MFA_BUSY, 'Lösenordet är sparat. Logga in igen' . ($mfa === 'none' ? '.' : ' när tvåstegsverifieringen fungerar igen.'));
            exit;
        }
        $error = (string) $done['error'];
        if (!empty($done['bad_link'])) {
            flow_pwlogin_soft_fail($key, FLOW_INVITE_FREE, $now);
            $status = 404;
        } else {
            $show = $token;
            $status = 422;
        }
    }
    if (flow_wants_json()) {
        flow_json(['ok' => false, 'error' => $error ?? 'Logga in först.'], $status === 200 ? 401 : $status);
    }
    http_response_code($status);
    flow_pwlogin_render('login', null, null, 0, '', flow_invite_html($show, $error));
    exit;
}
