<?php

declare(strict_types=1);

flow_deny_if_direct(__FILE__);

/**
 * Data-omslag (auth.login_email_release, extra mfa_scan=yes / mfa_reset=yes&tenant=&user=): återställer BARA en påbörjad men
 * obekräftad TOTP-aktivering (auth_users.totp_pending -> NULL) för exakt ett konto. Rör aldrig lösenord, inloggningsadress,
 * reservkoder, andra konton eller kundinställningar. Svaren har bara tekniska fält, aldrig adress, hash eller hemlighet.
 */

/** @return array<string, mixed> */
function flow_mfa_hook_base(bool $dryRun, string $state, array $more = []): array
{
    $ok = in_array($state, ['mfa_scan', 'would_reset_mfa', 'mfa_reset', 'no_pending'], true);

    return ['ok' => $ok, 'status' => $ok ? 200 : 400, 'dry_run' => $dryRun, 'state' => $state] + $more;
}

/** Saknade tabeller/kolumner ger false (no_table). */
function flow_mfa_hook_tables(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT id, tenant_id, email, password_hash, totp_pending, totp_confirmed_at, created_at FROM auth_users WHERE 1 = 0')->closeCursor();
        $pdo->query('SELECT id, status FROM tenants WHERE 1 = 0')->closeCursor();
    } catch (Throwable) {
        return false;
    }

    return true;
}

function flow_mfa_hook_tenant_status(PDO $pdo, int $tenant): string
{
    $st = $pdo->prepare('SELECT status FROM tenants WHERE id = ?');
    $st->execute([$tenant]);
    $s = strtolower((string) $st->fetchColumn());
    $st->closeCursor();

    return preg_match('/^[a-z_]{1,32}$/D', $s) === 1 ? $s : 'unknown';
}

function flow_mfa_hook_policy(int $tenant): string
{
    if (!function_exists('flow_login_settings_config_repo')) {
        return 'unknown';
    }
    try {
        // direkt läsning utan ensure(): ingen DDL från hooken; fel -> unknown (flow_mfa_policy faller tillbaka på 'all')
        $repo = flow_login_settings_config_repo();
        $p = $repo === null ? 'unknown' : (string) $repo->settingValue($tenant, 'mfa_policy');
        $p = $p === 'admin' || $p === 'all' ? $p : ($p === 'unknown' ? $p : 'off');
    } catch (Throwable) {
        return 'unknown';
    }

    return in_array($p, ['off', 'admin', 'all'], true) ? $p : 'unknown';
}

function flow_mfa_hook_service(PDO $pdo, int $tenant, int $user): bool
{
    try {
        $st = $pdo->prepare('SELECT service_account FROM auth_users WHERE id = ? AND tenant_id = ?');
        $st->execute([$user, $tenant]);
        $v = (int) $st->fetchColumn();
        $st->closeCursor();

        return $v === 1;
    } catch (Throwable) {
        return false; // kolumnen saknas: inga tjänstekonton
    }
}

/**
 * mfa_scan: läs-bara. Obekräftade konton med väntande aktivering i kund >= 2, senaste först, högst 10.
 *
 * @return array<string, mixed>
 */
function flow_mfa_scan_hook(PDO $pdo): array
{
    if (!flow_mfa_hook_tables($pdo)) {
        return flow_mfa_hook_base(true, 'no_table');
    }
    try {
        $rows = $pdo->query("SELECT id, tenant_id, password_hash, created_at FROM auth_users WHERE tenant_id >= 2 AND totp_confirmed_at IS NULL AND totp_pending IS NOT NULL AND totp_pending <> '' ORDER BY created_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $recent = $pdo->prepare('SELECT COUNT(*) FROM auth_users WHERE tenant_id >= 2 AND created_at >= ?');
        $recent->execute([date('Y-m-d H:i:s', time() - 86400)]);
        $recentN = (int) $recent->fetchColumn();
        $recent->closeCursor();
        $users = [];
        foreach (array_slice($rows, 0, 10) as $r) {
            $t = (int) $r['tenant_id'];
            $ts = strtotime((string) ($r['created_at'] ?? ''));
            $users[] = [
                'tenant' => $t,
                'user' => (int) $r['id'],
                'tenant_status' => flow_mfa_hook_tenant_status($pdo, $t),
                'mfa_policy' => flow_mfa_hook_policy($t),
                'has_password' => trim((string) ($r['password_hash'] ?? '')) !== '',
                'has_pending' => true,
                'has_confirmed' => false,
                'age_hours' => $ts === false ? null : max(0, intdiv(time() - $ts, 3600)),
                'service_account' => flow_mfa_hook_service($pdo, $t, (int) $r['id']),
            ];
        }
    } catch (Throwable $e) {
        error_log('auth: MFA-skanning misslyckades: ' . get_class($e));

        return flow_mfa_hook_base(true, 'no_table');
    }

    return flow_mfa_hook_base(true, 'mfa_scan', ['users_found' => count($rows), 'recent_users_24h' => $recentN, 'users' => $users]);
}

/** Läser kontot (tenant, id). Null när det saknas. $lock: FOR UPDATE på MySQL. */
function flow_mfa_hook_row(PDO $db, int $tenant, int $user, bool $lock): ?array
{
    $fu = $lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $q = 'SELECT id, email, totp_pending, totp_confirmed_at%s FROM auth_users WHERE tenant_id = ? AND id = ?' . ($fu ? ' FOR UPDATE' : '');
    try {
        $st = $db->prepare(sprintf($q, ', service_account'));
        $st->execute([$tenant, $user]);
    } catch (Throwable $e) {
        // bara "kolumnen saknas" tolereras (inga tjänstekonton); andra fel kastas vidare
        try {
            $db->query('SELECT service_account FROM auth_users WHERE 1 = 0')->closeCursor();
        } catch (Throwable) {
            $st = $db->prepare(sprintf($q, ''));
            $st->execute([$tenant, $user]);
            $st2 = $st;
        }
        if (!isset($st2)) {
            throw $e;
        }
    }
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();

    return is_array($r) ? $r : null;
}

function flow_mfa_hook_confirmed(array $r): bool
{
    return trim((string) ($r['totp_confirmed_at'] ?? '')) !== '';
}

function flow_mfa_hook_pending(array $r): bool
{
    return trim((string) ($r['totp_pending'] ?? '')) !== '';
}

/**
 * mfa_reset: nollställ väntande aktivering för (tenant, user). Bara obekräftade konton i kund >= 2.
 *
 * @return array<string, mixed>
 */
function flow_mfa_reset_hook(PDO $pdo, int $tenant, int $user, bool $dryRun): array
{
    if ($user < 1) {
        return flow_mfa_hook_base($dryRun, 'invalid');
    }
    if ($tenant < 2) {
        return flow_mfa_hook_base($dryRun, 'refused', ['reason' => 'tenant1_admin']);
    }
    if (!flow_mfa_hook_tables($pdo)) {
        return flow_mfa_hook_base($dryRun, 'no_table');
    }
    $facts = static function (string $state, array $r, array $more = []) use ($pdo, $tenant, $user, $dryRun): array {
        $policy = flow_mfa_hook_policy($tenant);

        return flow_mfa_hook_base($dryRun, $state, $more + [
            'tenant' => $tenant,
            'user' => $user,
            'tenant_status' => flow_mfa_hook_tenant_status($pdo, $tenant),
            'mfa_policy' => $policy,
            // admin-rollen avgörs inte här: 'unknown' när nivån är admin
            'required_after' => $policy === 'all' ? true : ($policy === 'off' ? false : 'unknown'),
            'has_pending_after' => flow_mfa_hook_pending($r),
            'has_confirmed' => flow_mfa_hook_confirmed($r),
        ]);
    };
    try {
        $r = flow_mfa_hook_row($pdo, $tenant, $user, false);
        if ($r === null) {
            return flow_mfa_hook_base($dryRun, 'missing', ['tenant' => $tenant, 'user' => $user]);
        }
        if (flow_mfa_hook_confirmed($r)) {
            return $facts('refused', $r, ['reason' => 'confirmed']);
        }
        if ((int) ($r['service_account'] ?? 0) === 1) {
            return $facts('refused', $r, ['reason' => 'service_account']);
        }
        require_once dirname(__DIR__) . '/platform_admin.php';
        $mine = [strtolower(trim((string) ($r['email'] ?? '')))];
        $lg = $pdo->prepare('SELECT email_normalized FROM auth_login_emails WHERE auth_user_id = ? AND tenant_id = ?');
        try {
            $lg->execute([$user, $tenant]);
            foreach ($lg->fetchAll(PDO::FETCH_COLUMN) as $x) {
                $mine[] = strtolower(trim((string) $x));
            }
        } catch (Throwable) {
            // inloggningstabellen saknas: bara kontots egen adress jämförs
        }
        foreach (flow_platform_admin_list() as $row) {
            if ((int) ($row['tenant'] ?? 0) === $tenant && in_array(strtolower(trim((string) ($row['email'] ?? ''))), $mine, true)) {
                return $facts('refused', $r, ['reason' => 'platform_admin']);
            }
        }
        if (!flow_mfa_hook_pending($r)) {
            return $facts('no_pending', $r);
        }
        if ($dryRun) {
            return $facts('would_reset_mfa', $r);
        }
        $done = flow_pdo_transaction($pdo, static function (PDO $tx) use ($tenant, $user): bool {
            $g = flow_mfa_hook_row($tx, $tenant, $user, true);
            if ($g === null || (int) ($g['service_account'] ?? 0) === 1 || flow_mfa_hook_confirmed($g) || !flow_mfa_hook_pending($g)) {
                throw new FlowLoginEmailReleaseAbort();
            }
            $up = $tx->prepare("UPDATE auth_users SET totp_pending = NULL WHERE id = ? AND tenant_id = ? AND totp_confirmed_at IS NULL AND totp_pending IS NOT NULL AND totp_pending <> ''");
            $up->execute([$user, $tenant]);
            if ($up->rowCount() !== 1) {
                throw new FlowLoginEmailReleaseAbort();
            }
            error_log('auth: väntande MFA nollställd (tenant ' . $tenant . ', konto ' . $user . ')');

            return true;
        });
        try {
            $after = flow_mfa_hook_row($pdo, $tenant, $user, false) ?? [];

            return $facts($done ? 'mfa_reset' : 'changed', $after);
        } catch (Throwable $e) {
            // skrivningen är committad: ett fel i efterläsningen får inte se ut som ett misslyckande
            error_log('auth: MFA-nollställning klar, efterläsningen misslyckades: ' . get_class($e));

            if (!$done) {
                return flow_mfa_hook_base($dryRun, 'changed', ['tenant' => $tenant, 'user' => $user]);
            }

            return flow_mfa_hook_base($dryRun, 'mfa_reset', ['tenant' => $tenant, 'user' => $user, 'has_pending_after' => false]);
        }
    } catch (FlowLoginEmailReleaseAbort) {
        return flow_mfa_hook_base($dryRun, 'changed', ['tenant' => $tenant, 'user' => $user]);
    } catch (Throwable $e) {
        error_log('auth: MFA-nollställning misslyckades: ' . get_class($e));

        return flow_mfa_hook_base($dryRun, 'failed');
    }
}
