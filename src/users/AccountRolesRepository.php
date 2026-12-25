<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/tenant_config/TenantConfigRepository.php';

/**
 * Enda stället som kör SQL för kontolistan och rollvalet på Användare (src/login_settings.php).
 * Roll = adressen finns i kundens egen tenant_settings.shared_login_emails. tenant_id i varje fråga: ett id från en annan kund hittas aldrig.
 * SQLite (bara testharnessen) och MySQL, parametrar. Inga lösenord eller hemligheter lämnar repositoryt.
 */
final class FlowAccountRolesRepository
{
    private const LIMIT = 500;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Kundens konton med inloggningsadress. name = etiketten (auth_users.label, trimmad; tom sträng om den saknas).
     *
     * @return list<array{id:int,email:string,login_email:string,has_password:bool,totp:bool,name:string}>
     */
    public function accounts(int $tenant): array
    {
        $st = $this->pdo->prepare(
            'SELECT u.id, u.email, u.label, u.password_hash, u.totp_confirmed_at, e.email_normalized FROM auth_users u'
            . ' INNER JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id'
            . ' WHERE u.tenant_id = ? ORDER BY u.id LIMIT ' . self::LIMIT
        );
        $st->execute([$tenant]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'email' => strtolower(trim((string) $row['email'])),
                'login_email' => strtolower(trim((string) $row['email_normalized'])),
                'has_password' => trim((string) ($row['password_hash'] ?? '')) !== '',
                'totp' => trim((string) ($row['totp_confirmed_at'] ?? '')) !== '',
                'name' => trim((string) ($row['label'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * Gör kontot till admin eller användare i kundens egen lista. Kontot slås upp med tenant-filter.
     * Listan lämnas aldrig tom, och en degradering som lämnar kunden utan någon admin som kan logga in (har valt lösenord) nekas.
     * Första ändringen i en kund (admin_roles_unified saknas): $seed (dagens admin-adresser från gamla admin_person_ids) läggs först in i listan
     * och admin_roles_unified = 1 sätts, så att ingen nuvarande admin tappar rollen och kontots egen roll styr helt därefter.
     *
     * @param list<string> $seed adresser som redan är admin via äldre källor (bara första gången)
     * @return 'ok'|'missing'|'last_admin'|'full'|'invalid'
     */
    public function setAdmin(int $tenant, int $userId, bool $admin, array $seed = []): string
    {
        return (string) flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $userId, $admin, $seed): string {
            $accounts = (new self($tx))->accounts($tenant);
            $target = null;
            foreach ($accounts as $a) {
                if ($a['id'] === $userId) {
                    $target = $a;
                    break;
                }
            }
            if ($target === null) {
                return 'missing';
            }
            $cfg = new FlowTenantConfigRepository($tx);
            $raw = $cfg->settingValue($tenant, 'shared_login_emails', true);
            $list = array_values(array_filter(array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', $raw ?? '')), static fn (string $x): bool => $x !== ''));
            $unified = $cfg->settingValue($tenant, 'admin_roles_unified', true) === '1';
            if (!$unified) {
                foreach ($seed as $x) {
                    $x = strtolower(trim($x));
                    if ($x !== '' && !in_array($x, $list, true) && flow_shared_login_emails_clean([$x]) === [$x]) {
                        $list[] = $x;
                    }
                }
            }
            $mine = array_values(array_unique(array_filter([$target['login_email'], $target['email']], static fn (string $x): bool => $x !== '')));
            if ($admin) {
                if (array_intersect($mine, $list) !== []) {
                    return $this->commitRoles($cfg, $tenant, $unified, implode(',', $list));
                }
                $add = $mine[0];
                if (str_contains($add, ',') || str_contains($add, '"') || flow_shared_login_emails_clean([$add]) !== [$add]) {
                    return 'invalid';
                }
                $new = [...$list, $add];
            } else {
                $new = array_values(array_diff($list, $mine));
                if ($new === $list) {
                    return $this->commitRoles($cfg, $tenant, $unified, implode(',', $list));
                }
                $real = [];
                foreach ($accounts as $a) {
                    if (!$a['has_password']) {
                        continue; // inbjuden som ännu inte aktiverat kontot kan inte logga in
                    }
                    $real[$a['login_email']] = $real[$a['email']] = true;
                }
                if (array_filter($new, static fn (string $x): bool => isset($real[$x])) === []) {
                    return 'last_admin';
                }
            }
            $value = implode(',', $new);
            if ($value === '') {
                return 'last_admin';
            }
            if (strlen($value) > 512) {
                return 'full';
            }

            return $this->commitRoles($cfg, $tenant, $unified, $value);
        });
    }

    /** Sparar listan (och på första ändringen markeringen att kontoroller gäller). Värdet är redan kontrollerat. */
    private function commitRoles(FlowTenantConfigRepository $cfg, int $tenant, bool $unified, string $value): string
    {
        if ($value === '' || strlen($value) > 512) {
            return $value === '' ? 'last_admin' : 'full';
        }
        $cfg->putSetting($tenant, 'shared_login_emails', $value);
        if (!$unified) {
            $cfg->putSetting($tenant, 'admin_roles_unified', '1');
        }

        return 'ok';
    }

    /**
     * Kontots etikett- och inloggningsadress, slagna upp med tenant-filter (null = finns inte i kunden). För bekräftelsesidan.
     *
     * @return array{id:int,fp:string,email:string,login_email:string}|null
     */
    public function accountFor(int $tenant, int $userId): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT u.id, u.fp, u.email, e.email_normalized FROM auth_users u'
            . ' LEFT JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id'
            . ' WHERE u.id = ? AND u.tenant_id = ?'
        );
        $st->execute([$userId, $tenant]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'fp' => (string) $row['fp'],
            'email' => strtolower(trim((string) $row['email'])),
            'login_email' => strtolower(trim((string) ($row['email_normalized'] ?? ''))),
        ];
    }

    /**
     * Raderar kontot och allt som hänger på det (reservkoder, återställnings- och inbjudningslänkar, överlämning, fp-alias, inloggningsadress),
     * tar adressen ur kundens shared_login_emails och loggar ut kontots sessioner (auth_gen i KUNDENS nyckel, inte förfrågans).
     * Allt eller inget. auth_terms_accepted lämnas (historik). $dryRun kör bara spärrarna.
     *
     * @param ?string $callerEmail Anroparens inloggningsadress; null nekas som 'self'.
     * @param list<array{tenant:int,email:string}> $protected flow_platform_admin_list()
     * @param bool $system Systemanropare (Data-omslag, ingen inloggad): själv-spärren gäller inte, alla andra gör det.
     * @param ?string $expectEmail Om satt: kontots inloggningsadress (annars etiketten) måste vara denna, annars 'missing'. Kontrolleras i transaktionen.
     * @return 'ok'|'missing'|'self'|'last_admin'|'platform_admin'|'tenant1_admin'|'service_account'
     */
    public function deleteAccount(int $tenant, int $userId, ?string $callerEmail, int $callerTenant, array $protected, bool $dryRun = false, bool $system = false, ?string $expectEmail = null): string
    {
        return (string) flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $userId, $callerEmail, $callerTenant, $protected, $dryRun, $system, $expectEmail): string {
            $mysql = $tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($mysql) {
                $lock = $tx->prepare('SELECT id FROM auth_users WHERE id = ? AND tenant_id = ? FOR UPDATE');
                $lock->execute([$userId, $tenant]);
                $lock->closeCursor();
            }
            $repo = new self($tx);
            $target = $repo->accountFor($tenant, $userId);
            if ($target === null) {
                return 'missing';
            }
            if (!$system && $target['login_email'] === '') {
                return 'missing'; // rad utan inloggningsrad är inget konto i UI; bara Data-omslag når den via etiketten
            }
            // Data-omslag: kontots riktiga inloggningsadress (etiketten bara när inloggningsrad saknas) ska vara den som efterfrågades.
            if ($expectEmail !== null && strtolower(trim($expectEmail)) !== ($target['login_email'] !== '' ? $target['login_email'] : $target['email'])) {
                return 'missing';
            }
            $mine = array_values(array_unique(array_filter([$target['login_email'], $target['email']], static fn (string $x): bool => $x !== '')));
            $caller = strtolower(trim((string) $callerEmail));
            if (!$system && ($caller === '' || ($tenant === $callerTenant && in_array($caller, $mine, true)))) {
                return 'self';
            }
            foreach ($protected as $row) {
                if ((int) ($row['tenant'] ?? 0) === $tenant && in_array(strtolower(trim((string) ($row['email'] ?? ''))), $mine, true)) {
                    return 'platform_admin';
                }
            }
            try {
                $sa = $tx->prepare('SELECT service_account FROM auth_users WHERE id = ? AND tenant_id = ?');
                $sa->execute([$userId, $tenant]);
                $isService = (int) $sa->fetchColumn() === 1;
                $sa->closeCursor();
            } catch (PDOException $e) {
                if (!self::missing($e)) {
                    throw $e;
                }
                $isService = false; // kolumnen finns inte: inga tjänstekonton
            }
            if ($isService) {
                return 'service_account';
            }
            $cfg = new FlowTenantConfigRepository($tx);
            $raw = $cfg->settingValue($tenant, 'shared_login_emails', true);
            if ($raw === null) {
                return $tenant === 1 ? 'tenant1_admin' : 'last_admin'; // adminkällan saknas i SQL: neka hellre
            }
            $list = array_values(array_filter(array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', $raw)), static fn (string $x): bool => $x !== ''));
            $isAdmin = array_intersect($mine, $list) !== [];
            if ($tenant === 1 && $cfg->settingValue(1, 'admin_roles_unified') !== '1') {
                // Kund 1 före första roll-sparningen: admin följer fortfarande de gamla personerna. Admin-konton rörs inte här.
                // Efter övergången (admin_roles_unified = 1) gäller samma last_admin-regel som i alla kunder.
                // Läses med transaktionens PDO och kund 1, aldrig förfrågans kund. Saknas data nekas hellre.
                $ids = $cfg->settingValue(1, 'admin_person_ids');
                if ($isAdmin || $ids === null || trim($ids) === '') {
                    return 'tenant1_admin';
                }
                $adminIds = array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', $ids));
                $people = $cfg->read(1)['people'];
                if ($people === []) {
                    return 'tenant1_admin';
                }
                foreach ($people as $p) {
                    if (in_array(strtolower(trim((string) ($p['id'] ?? ''))), $adminIds, true) && in_array(strtolower(trim((string) ($p['email'] ?? ''))), $mine, true)) {
                        return 'tenant1_admin';
                    }
                }
            } elseif ($isAdmin) {
                $real = [];
                foreach ($repo->accounts($tenant) as $a) {
                    if ($a['id'] === $userId || !$a['has_password']) {
                        continue; // inbjuden som ännu inte aktiverat kontot kan inte logga in
                    }
                    $real[$a['login_email']] = $real[$a['email']] = true;
                }
                if (array_filter(array_diff($list, $mine), static fn (string $x): bool => isset($real[$x])) === []) {
                    return 'last_admin';
                }
            }
            if ($dryRun) {
                return 'ok';
            }
            $fps = [];
            if ($target['fp'] !== '') {
                $fps[] = $target['fp'];
            }
            $al = $tx->prepare('SELECT fp FROM auth_fp_alias WHERE auth_user_id = ? AND tenant_id = ?');
            $al->execute([$userId, $tenant]);
            foreach ($al->fetchAll(PDO::FETCH_COLUMN) as $fp) {
                $fps[] = (string) $fp;
            }
            // Barn först. Bara «tabellen finns inte» (äldre installation) hoppas över, alla andra fel rullar tillbaka.
            $children = [
                'DELETE FROM auth_backup_codes WHERE auth_user_id = ? AND tenant_id = ?',
                'DELETE FROM auth_password_resets WHERE auth_user_id = ? AND tenant_id = ?',
                'DELETE FROM auth_account_invites WHERE auth_user_id = ? AND tenant_id = ?',
                'DELETE FROM auth_handoff WHERE auth_user_id = ? AND tenant_id = ?',
                'DELETE FROM auth_fp_alias WHERE auth_user_id = ? AND tenant_id = ?',
                'DELETE FROM auth_login_emails WHERE auth_user_id = ? AND tenant_id = ?',
            ];
            foreach ($children as $del) {
                try {
                    $tx->prepare($del)->execute([$userId, $tenant]);
                } catch (PDOException $e) {
                    if (!self::missing($e)) {
                        throw $e;
                    }
                }
            }
            $d = $tx->prepare('DELETE FROM auth_users WHERE id = ? AND tenant_id = ?');
            $d->execute([$userId, $tenant]);
            if ($d->rowCount() !== 1) {
                throw new RuntimeException('auth_users: raden kunde inte raderas');
            }
            $new = array_values(array_diff($list, $mine));
            if ($isAdmin && $new !== []) {
                $cfg->putSetting($tenant, 'shared_login_emails', implode(',', $new)); // aldrig tom: last_admin ovan
            }
            // Utloggning överallt: kakor utfärdade före gränsen dör. Kundens egen nyckel (som flow_auth_generation_key() i kunden).
            foreach (array_unique($fps) as $fp) {
                $key = $tenant === 1 ? 'auth_gen_' . $fp : 'auth_gen_' . $tenant . '_' . $fp;
                $g = $tx->prepare($tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'SELECT value FROM settings WHERE `key` = ?' : 'SELECT value FROM settings WHERE "key" = ?');
                $g->execute([$key]);
                $prev = (int) $g->fetchColumn();
                $g->closeCursor();
                if (!flow_settings_put($tx, $tx->getAttribute(PDO::ATTR_DRIVER_NAME), $key, (string) max(time() + 1, $prev + 1))) {
                    throw new RuntimeException('auth_gen kunde inte sättas');
                }
            }

            return 'ok';
        });
    }

    /** Saknad tabell/kolumn (MySQL 42S02/42S22, SQLite «no such table/column»). */
    private static function missing(PDOException $e): bool
    {
        return in_array((string) $e->getCode(), ['42S02', '42S22'], true) || preg_match('/no such (table|column)/i', $e->getMessage()) === 1;
    }
}
