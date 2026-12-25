<?php

declare(strict_types=1);

flow_deny_if_direct(__FILE__);

/**
 * hook.php: auth.login_email_release. Engångsverktyg via Data-omslag: frigör en vilande inloggningsadress (reservationen i
 * auth_login_emails) och ogiltigförklarar kontots oanvända inbjudningar. Läser ALLA tenants. Rör aldrig auth_users, tenant_settings,
 * andra konton eller adresser, och skriver aldrig när något konto med adressen har lösenord eller TOTP (state active).
 * dry_run är standard true; bara uttryckligen false (bool) skriver. Ingen DDL. Svaret har bara tekniska fält, aldrig adress, hash, token eller namn.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_login_email_release_hook_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    require_once dirname(__DIR__) . '/password_login.php';
    $dryRun = !(array_key_exists('dry_run', $input) && $input['dry_run'] === false);
    $mfaScan = ($input['mfa_scan'] ?? null) === true;
    $mfaReset = ($input['mfa_reset'] ?? null) === true;
    if (($mfaScan || $mfaReset) && !isset($input['email'])) {
        require_once __DIR__ . '/MfaResetHook.php';
        require_once dirname(__DIR__) . '/login_settings.php';
        $pdo = flow_store()->pdo();
        if ($mfaScan) {
            return flow_mfa_scan_hook($pdo);
        }
        $t = $input['tenant'] ?? null;
        $u = $input['user'] ?? null;

        return is_int($t) && is_int($u) ? flow_mfa_reset_hook($pdo, $t, $u, $dryRun) : flow_mfa_hook_base($dryRun, 'invalid');
    }
    $email = flow_pwlogin_email(is_string($input['email'] ?? null) ? $input['email'] : '');
    $out = static function (string $state, array $facts = [], int $released = 0) use ($dryRun): array {
        $ok = in_array($state, ['free', 'would_release', 'released', 'active', 'orphan_user', 'would_delete', 'deleted'], true);

        return [
            'ok' => $ok,
            'status' => $ok ? 200 : 400,
            'dry_run' => $dryRun,
            'state' => $state,
            'reservation' => $facts['reservation'] ?? false,
            'reservation_tenant' => $facts['reservation_tenant'] ?? null,
            'users_found' => $facts['users_found'] ?? 0,
            'users' => $facts['users'] ?? [],
            'released' => $released,
        ] + (isset($facts['reason']) ? ['reason' => $facts['reason']] : []);
    };
    if ($email === '') {
        return $out('invalid');
    }
    $pdo = flow_store()->pdo();
    try {
        $pdo->query('SELECT email_normalized, auth_user_id, tenant_id FROM auth_login_emails WHERE 1 = 0')->closeCursor();
        $pdo->query('SELECT id, tenant_id, email, password_hash, password_set_at, totp_confirmed_at FROM auth_users WHERE 1 = 0')->closeCursor();
        $pdo->query('SELECT auth_user_id, tenant_id, expires_at, used_at FROM auth_account_invites WHERE 1 = 0')->closeCursor();
        $pdo->query('SELECT id, status FROM tenants WHERE 1 = 0')->closeCursor();
    } catch (Throwable) {
        return $out('no_table');
    }

    if (($input['delete_account'] ?? null) === true) {
        return flow_login_email_delete_account($pdo, $email, $dryRun, $out);
    }

    $f = [];
    try {
        $f = flow_login_email_release_facts($pdo, $email, false);
        if ($dryRun || $f['state'] !== 'would_release') {
            return $out($f['state'], $f);
        }
        $released = flow_pdo_transaction($pdo, static function (PDO $tx) use ($email): int {
            $g = flow_login_email_release_facts($tx, $email, true);
            if ($g['state'] !== 'would_release') {
                throw new FlowLoginEmailReleaseAbort();
            }
            $uid = (int) $g['login_user'];
            $tenant = (int) $g['reservation_tenant'];
            $del = $tx->prepare('DELETE FROM auth_login_emails WHERE email_normalized = ? AND auth_user_id = ? AND tenant_id = ?');
            $del->execute([$email, $uid, $tenant]);
            if ($del->rowCount() !== 1) {
                throw new FlowLoginEmailReleaseAbort();
            }
            // Alla vilande konton med adressen (även utan login-rad eller i annan kund): oanvända länkar ogiltigförklaras, så ingen gammal länk kan återta adressen.
            $inv = $tx->prepare('UPDATE auth_account_invites SET used_at = ? WHERE auth_user_id = ? AND tenant_id = ? AND used_at IS NULL');
            $now = flow_pwlogin_sql_time(flow_auth_now());
            foreach ((array) $g['user_keys'] as $k) {
                $inv->execute([$now, (int) $k[0], (int) $k[1]]);
            }
            error_log('auth: inloggningsadress frigjord (tenant ' . $tenant . ')');

            return 1;
        });
    } catch (FlowLoginEmailReleaseAbort) {
        // Läget ändrades mellan läsningen och skrivningen: transaktionen är återrullad, inget skrevs.
        return $out('changed', $f);
    } catch (Throwable $e) {
        error_log('auth: frigöring av inloggningsadress misslyckades: ' . get_class($e));

        return $out('no_table');
    }

    try {
        $after = flow_login_email_release_facts($pdo, $email, false);
    } catch (Throwable) {
        $after = [];
    }

    return $out('released', $after, (int) $released);
}

/**
 * delete_account=true: radera det enda kontot med adressen (hela systemet) som systemanropare via FlowAccountRolesRepository::deleteAccount.
 * Själv-spärren gäller inte (ingen inloggad), alla andra spärrar gäller. Logg och svar har kund och id, aldrig adress.
 * Adressen skickas med och kontrolleras i transaktionen mot kontots inloggningsadress: etikett-bara-träff eller kapplöpning ger refused (missing), aldrig radering.
 *
 * Köra (workflow Data-omslag, åtgärd auth.login_email_release): extra `email=<adress>&delete_account=yes`, exakt den ordningen. Kör ALLTID mode=dry först
 * (svarar would_delete) och mode=write sedan. Spärrar (state refused, reason): last_admin, platform_admin, tenant1_admin, service_account, missing; ingen själv-spärr.
 * ambiguous = adressen finns på fler än ett konto, inget raderas. Hård radering: lösenord, TOTP, reservkoder, länkar och inloggningsadress försvinner. Kräver Jonathans ja.
 *
 * @param callable(string, array=, int=): array $out
 * @return array<string, mixed>
 */
function flow_login_email_delete_account(PDO $pdo, string $email, bool $dryRun, callable $out): array
{
    try {
        $f = flow_login_email_release_facts($pdo, $email, false);
        $keys = (array) $f['user_keys'];
        if (count($keys) === 0) {
            return $out('free', $f);
        }
        if (count($keys) !== 1) {
            return $out('ambiguous', $f);
        }
        require_once dirname(__DIR__) . '/platform_admin.php';
        require_once __DIR__ . '/AccountRolesRepository.php';
        [$uid, $tenant] = [(int) $keys[0][0], (int) $keys[0][1]];
        $res = (new FlowAccountRolesRepository($pdo))->deleteAccount($tenant, $uid, null, 0, flow_platform_admin_list(), $dryRun, true, $email);
    } catch (Throwable $e) {
        error_log('auth: radering av konto via Data-omslag misslyckades: ' . get_class($e));

        return $out('failed');
    }
    if ($res !== 'ok') {
        return $out('refused', $f + ['reason' => $res]);
    }
    if ($dryRun) {
        return $out('would_delete', $f);
    }
    if (function_exists('flow_tenant_config_reset')) {
        flow_tenant_config_reset();
    }
    error_log('auth: konto raderat via Data-omslag (tenant ' . $tenant . ', konto ' . $uid . ')');

    return $out('deleted', $f);
}

final class FlowLoginEmailReleaseAbort extends RuntimeException
{
}

/**
 * Läser adressens reservation, alla konton med adressen (alla kunder) och deras inbjudningar. Bara läsning.
 * $lock: FOR UPDATE på MySQL (SQLite har inget).
 *
 * @return array<string, mixed> state, reservation, reservation_tenant, login_user, users_found, users
 */
function flow_login_email_release_facts(PDO $db, string $email, bool $lock): array
{
    $forUpdate = $lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $st = $db->prepare($forUpdate
        ? 'SELECT auth_user_id, tenant_id FROM auth_login_emails WHERE email_normalized = ? FOR UPDATE'
        : 'SELECT auth_user_id, tenant_id FROM auth_login_emails WHERE email_normalized = ?');
    $st->execute([$email]);
    $login = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    $loginUser = is_array($login) ? (int) $login['auth_user_id'] : 0;

    $st = $db->prepare($forUpdate
        ? 'SELECT id, tenant_id, password_hash, password_set_at, totp_confirmed_at FROM auth_users WHERE LOWER(TRIM(email)) = ? OR id = ? ORDER BY tenant_id, id FOR UPDATE'
        : 'SELECT id, tenant_id, password_hash, password_set_at, totp_confirmed_at FROM auth_users WHERE LOWER(TRIM(email)) = ? OR id = ? ORDER BY tenant_id, id');
    $st->execute([$email, $loginUser]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();

    $now = flow_pwlogin_sql_time(flow_auth_now());
    $users = [];
    $keys = [];
    $active = false;
    foreach ($rows as $r) {
        $uid = (int) $r['id'];
        $tid = (int) $r['tenant_id'];
        $keys[] = [$uid, $tid];
        $pw = trim((string) ($r['password_hash'] ?? '')) !== '' || trim((string) ($r['password_set_at'] ?? '')) !== '';
        $totp = trim((string) ($r['totp_confirmed_at'] ?? '')) !== '';
        $active = $active || $pw || $totp;
        $inv = $db->prepare('SELECT COUNT(*), SUM(CASE WHEN used_at IS NULL AND expires_at >= ? THEN 1 ELSE 0 END) FROM auth_account_invites WHERE auth_user_id = ? AND tenant_id = ?');
        $inv->execute([$now, $uid, $tid]);
        $c = $inv->fetch(PDO::FETCH_NUM) ?: [0, 0];
        $inv->closeCursor();
        $ts = $db->prepare('SELECT status FROM tenants WHERE id = ?');
        $ts->execute([$tid]);
        $status = strtolower((string) $ts->fetchColumn());
        $ts->closeCursor();
        $listed = false;
        try {
            $ss = $db->prepare('SELECT v FROM tenant_settings WHERE tenant_id = ? AND k = ?');
            $ss->execute([$tid, 'shared_login_emails']);
            $v = $ss->fetchColumn();
            $ss->closeCursor();
            $listed = $v !== false && in_array($email, array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', (string) $v)), true);
        } catch (Throwable) {
            $listed = false; // tabellen saknas: inget att läsa
        }
        $users[] = [
            'tenant' => $tid,
            'tenant_status' => preg_match('/^[a-z_]{1,32}$/', $status) === 1 ? $status : 'unknown',
            'has_password' => $pw,
            'has_totp' => $totp,
            'invites_open' => (int) $c[1],
            'invites_total' => (int) $c[0],
            'in_admin_list' => $listed,
            'has_login_row' => $uid === $loginUser,
        ];
    }
    $state = match (true) {
        $active => 'active',
        $loginUser > 0 => 'would_release',
        $users !== [] => 'orphan_user',
        default => 'free',
    };

    return [
        'state' => $state,
        'reservation' => $loginUser > 0,
        'reservation_tenant' => is_array($login) ? (int) $login['tenant_id'] : null,
        'login_user' => $loginUser,
        'users_found' => count($users),
        'user_keys' => $keys,
        'users' => array_slice($users, 0, 10),
    ];
}
