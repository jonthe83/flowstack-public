<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/PasswordLoginRepository.php';
require_once dirname(__DIR__) . '/tenant_config/TenantConfigRepository.php';

/**
 * Enda stället som kör SQL för aktiveringslänken (src/account_invite.php): auth_account_invites (bara SHA-256 av token)
 * och reservationen av inloggningsadressen i auth_login_emails när en kund skapas. Lösenordet sätts via
 * FlowPasswordLoginRepository::setPassword i samma transaktion som token förbrukas.
 * Läser över alla tenants med flit: länken avgör kontot och kunden. SQLite (bara testharnessen) och MySQL, parametrar.
 * Ingen JSON. Inget utskick. Inga token, lösenord eller adresser i klartext i loggen.
 */
final class FlowAccountInviteRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Tabellerna finns. False före migreringen. */
    public function ready(): bool
    {
        try {
            $this->pdo->query('SELECT token_hash, auth_user_id, tenant_id, expires_at, used_at, created_at FROM auth_account_invites WHERE 1 = 0')->closeCursor();
            $this->pdo->query('SELECT email_normalized, auth_user_id, tenant_id FROM auth_login_emails WHERE 1 = 0')->closeCursor();
            $this->pdo->query('SELECT password_hash FROM auth_users WHERE 1 = 0')->closeCursor();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Adressen är redan inloggningsadress för något konto (alla kunder). */
    public function emailTaken(string $email): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM auth_login_emails WHERE email_normalized = ? LIMIT 1');
        $st->execute([$email]);
        $found = $st->fetchColumn() !== false;
        $st->closeCursor();

        return $found;
    }

    /** Adressen är inloggningsadress för ett konto i just den här kunden (tenant_id bundet). */
    public function emailOwnedByTenant(string $email, int $tenant): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM auth_login_emails WHERE email_normalized = ? AND tenant_id = ? LIMIT 1');
        $st->execute([$email, $tenant]);
        $found = $st->fetchColumn() !== false;
        $st->closeCursor();

        return $found;
    }

    /**
     * Reserverar inloggningsadressen för kontot. False när den hör till ett annat konto.
     * Anropas i skaparens transaktion (TenantProvisionRepository::create) eller i reissue().
     */
    public function reserveEmail(string $email, int $userId, int $tenant, string $now): bool
    {
        $st = $this->pdo->prepare('SELECT auth_user_id FROM auth_login_emails WHERE email_normalized = ?');
        $st->execute([$email]);
        $holder = $st->fetchColumn();
        $st->closeCursor();
        if ($holder !== false) {
            return (int) $holder === $userId;
        }
        $this->pdo->prepare('INSERT INTO auth_login_emails (email_normalized, auth_user_id, tenant_id, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$email, $userId, $tenant, $now]);

        return true;
    }

    /**
     * Antal länkar som skapats i kunden sedan $since (använda eller inte). Taket för inbjudningsmejl per timme.
     * shortcut: inget index på (tenant_id, created_at), tabellen är liten; lägg till ett om den växer.
     */
    public function countCreatedSince(int $tenant, string $since): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM auth_account_invites WHERE tenant_id = ? AND created_at >= ?');
        $st->execute([$tenant, $since]);
        $n = (int) $st->fetchColumn();
        $st->closeCursor();

        return $n;
    }

    /** Sparar en ny länk (bara hashen). Gamla, utgångna rader tas bort i samma veva. */
    public function create(string $tokenHash, int $userId, int $tenant, string $expiresAt, string $now, string $pruneBefore): void
    {
        $this->pdo->prepare('DELETE FROM auth_account_invites WHERE expires_at < ?')->execute([$pruneBefore]);
        $this->pdo->prepare('INSERT INTO auth_account_invites (token_hash, auth_user_id, tenant_id, expires_at, used_at, created_at) VALUES (?, ?, ?, ?, NULL, ?)')
            ->execute([$tokenHash, $userId, $tenant, $expiresAt, $now]);
    }

    /**
     * Oanvänd, giltig länk för ett konto som ännu saknar lösenord, i en aktiv kund.
     *
     * @return array{auth_user_id:int,tenant_id:int,email:string,login_email:string}|null
     */
    public function find(string $tokenHash, string $now): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT i.auth_user_id, i.tenant_id, u.email, e.email_normalized FROM auth_account_invites i'
            . ' INNER JOIN auth_users u ON u.id = i.auth_user_id AND u.tenant_id = i.tenant_id'
            . ' INNER JOIN tenants t ON t.id = i.tenant_id'
            . ' LEFT JOIN auth_login_emails e ON e.auth_user_id = i.auth_user_id AND e.tenant_id = i.tenant_id'
            . ' WHERE i.token_hash = ? AND i.used_at IS NULL AND i.expires_at >= ? AND t.status = ?'
            . ' AND (u.password_hash IS NULL OR u.password_hash = ?) LIMIT 1'
        );
        $st->execute([$tokenHash, $now, 'active', '']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return [
            'auth_user_id' => (int) $row['auth_user_id'],
            'tenant_id' => (int) $row['tenant_id'],
            'email' => (string) $row['email'],
            'login_email' => (string) ($row['email_normalized'] ?? ''),
        ];
    }

    /**
     * I en transaktion: förbrukar token, ogiltigförklarar kontots övriga länkar och sätter lösenordet via setPassword
     * (password_hash, password_set_at, auth_login_emails). False när token redan är använd, har gått ut eller kontot
     * redan har lösenord. Inget ändras då.
     */
    public function consume(string $tokenHash, int $userId, int $tenant, string $email, string $passwordHash, string $now): bool
    {
        try {
            return (bool) flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tokenHash, $userId, $tenant, $email, $passwordHash, $now): bool {
                $use = $tx->prepare('UPDATE auth_account_invites SET used_at = ? WHERE token_hash = ? AND auth_user_id = ? AND tenant_id = ? AND used_at IS NULL AND expires_at >= ?');
                $use->execute([$now, $tokenHash, $userId, $tenant, $now]);
                if ($use->rowCount() !== 1) {
                    return false;
                }
                $tx->prepare('UPDATE auth_account_invites SET used_at = ? WHERE auth_user_id = ? AND tenant_id = ? AND used_at IS NULL')
                    ->execute([$now, $userId, $tenant]);
                $pw = $tx->prepare('SELECT password_hash FROM auth_users WHERE id = ? AND tenant_id = ?');
                $pw->execute([$userId, $tenant]);
                $current = $pw->fetchColumn();
                $pw->closeCursor();
                if ($current === false || trim((string) $current) !== '') {
                    throw new FlowAccountInviteRejected();
                }
                if ((new FlowPasswordLoginRepository($tx))->setPassword($tenant, $userId, $email, $passwordHash, $now) !== 'ok') {
                    throw new FlowAccountInviteRejected();
                }

                return true;
            });
        } catch (FlowAccountInviteRejected) {
            return false; // rullat tillbaka: token är fortfarande oanvänd, men kontot kan inte aktiveras med den
        }
    }

    /**
     * Första kontot (lägsta id) per kund utom tenant 1, när det ännu saknar lösenord. Tom när tabellerna saknas.
     *
     * @return array<int, array{auth_user_id:int,email:string}> per tenant-id
     */
    public function pendingFirstAccounts(): array
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT u.tenant_id, u.id, u.email FROM auth_users u'
                . ' WHERE u.tenant_id <> ? AND u.id = (SELECT MIN(x.id) FROM auth_users x WHERE x.tenant_id = u.tenant_id)'
                . ' AND (u.password_hash IS NULL OR u.password_hash = ?) LIMIT 2000'
            );
            $st->execute([1, '']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['tenant_id']] = ['auth_user_id' => (int) $r['id'], 'email' => (string) $r['email']];
        }

        return $out;
    }

    /**
     * Ny länk för ett konto i kunden: ogiltigförklarar oanvända länkar och sparar den nya, i en transaktion.
     * Utan $userId kundens första konto (Kunder: «Ny aktiveringslänk»), annars just det kontot i kunden.
     * Bara när kunden är aktiv och kontot saknar lösenord. Reserverar adressen om den saknas.
     *
     * @return array{state:'ok'|'missing'|'has_password'|'taken',email?:string}
     */
    public function reissue(int $tenant, string $tokenHash, string $expiresAt, string $now, string $pruneBefore, callable $normalize, ?int $userId = null): array
    {
        if ($tenant <= 1 || ($userId !== null && $userId <= 0)) {
            return ['state' => 'missing'];
        }

        return flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $tokenHash, $expiresAt, $now, $pruneBefore, $normalize, $userId): array {
            $st = $tx->prepare(
                'SELECT u.id, u.email, u.password_hash FROM auth_users u INNER JOIN tenants t ON t.id = u.tenant_id'
                . ' WHERE u.tenant_id = ? AND t.status = ? AND u.id >= ? AND u.id <= ? ORDER BY u.id LIMIT 1'
            );
            $st->execute([$tenant, 'active', $userId ?? 1, $userId ?? PHP_INT_MAX]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (!is_array($row)) {
                return ['state' => 'missing'];
            }
            if (trim((string) ($row['password_hash'] ?? '')) !== '') {
                return ['state' => 'has_password'];
            }
            $userId = (int) $row['id'];
            $repo = new self($tx);
            $em = $tx->prepare('SELECT email_normalized FROM auth_login_emails WHERE auth_user_id = ? AND tenant_id = ?');
            $em->execute([$userId, $tenant]);
            $email = (string) ($em->fetchColumn() ?: '');
            $em->closeCursor();
            if ($email === '') {
                $email = (string) $normalize((string) $row['email']);
                if ($email === '' || !$repo->reserveEmail($email, $userId, $tenant, $now)) {
                    return ['state' => 'taken'];
                }
            }
            $tx->prepare('UPDATE auth_account_invites SET used_at = ? WHERE auth_user_id = ? AND tenant_id = ? AND used_at IS NULL')
                ->execute([$now, $userId, $tenant]);
            $repo->create($tokenHash, $userId, $tenant, $expiresAt, $now, $pruneBefore);

            return ['state' => 'ok', 'email' => $email];
        });
    }

    /**
     * Inbjudan av en extra användare i en befintlig, aktiv kund (inte tenant 1), i en transaktion: nytt konto i
     * auth_users (hash av en slumpad hemlighet som aldrig visas, bara för kakbindningen), reserverad inloggningsadress
     * och en länk (bara hashen). Inget lösenord. Adressen är unik över alla kunder; är den tagen skapas inget.
     *
     * $admin (bara Kunder-vägen): 'none' ingen admin, 'yes' adressen läggs i kundens shared_login_emails, 'auto' bara när kundens
     * egen lista är tom (första användaren). Samma transaktion som kontot: allt eller inget. Ger admin => true när adressen blev admin.
     *
     * @param array{email:string,label:string,hash:string,fp:string,login_email:string,token_hash:string,expires_at:string,now:string,prune_before:string} $u
     * @param 'none'|'yes'|'auto' $admin
     * @return array{state:'ok'|'missing'|'taken'|'admin_full'|'admin_invalid',auth_user_id?:int,admin?:bool}
     */
    public function addUser(int $tenant, array $u, string $admin = 'none'): array
    {
        if ($tenant < 1) {
            return ['state' => 'missing'];
        }

        try {
            return $this->addUserTx($tenant, $u, $admin);
        } catch (FlowAccountInviteRejected) {
            return ['state' => 'taken']; // rullat tillbaka: adressen togs samtidigt av ett annat konto
        }
    }

    /**
     * @param array<string, string> $u
     * @return array{state:'ok'|'missing'|'taken'|'admin_full'|'admin_invalid',auth_user_id?:int,admin?:bool}
     */
    private function addUserTx(int $tenant, array $u, string $admin): array
    {
        return flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $u, $admin): array {
            $st = $tx->prepare('SELECT 1 FROM tenants WHERE id = ? AND status = ?');
            $st->execute([$tenant, 'active']);
            $active = $st->fetchColumn() !== false;
            $st->closeCursor();
            if (!$active) {
                return ['state' => 'missing'];
            }
            $repo = new self($tx);
            if ($repo->emailTaken($u['login_email'])) {
                return ['state' => 'taken'];
            }
            $isAdmin = false;
            if ($admin !== 'none') {
                $res = (new FlowTenantConfigRepository($tx))->addSharedLoginEmail($tenant, $u['email'], $admin === 'auto');
                if ($res === 'full') {
                    return ['state' => 'admin_full'];
                }
                if ($res === 'invalid') {
                    return ['state' => 'admin_invalid']; // inget skrivet än: transaktionen skapar inget konto
                }
                $isAdmin = $res === 'added' || $res === 'present';
            }
            $tx->prepare('INSERT INTO auth_users (tenant_id, fp, hash, email, label, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$tenant, $u['fp'], $u['hash'], $u['email'], $u['label'], $u['now']]);
            $id = $tx->prepare('SELECT id FROM auth_users WHERE tenant_id = ? AND fp = ?');
            $id->execute([$tenant, $u['fp']]);
            $userId = (int) $id->fetchColumn();
            $id->closeCursor();
            if ($userId <= 0 || !$repo->reserveEmail($u['login_email'], $userId, $tenant, $u['now'])) {
                throw new FlowAccountInviteRejected(); // rullar tillbaka kontot
            }
            $repo->create($u['token_hash'], $userId, $tenant, $u['expires_at'], $u['now'], $u['prune_before']);

            return ['state' => 'ok', 'auth_user_id' => $userId, 'admin' => $isAdmin];
        });
    }

    /**
     * Kundens konton med reserverad inloggningsadress som ännu saknar lösenord (väntar på aktivering). Tom för
     * tenant 1 och när tabellerna saknas. Inga hashar eller token.
     *
     * @return list<array{auth_user_id:int,email:string}>
     */
    public function pendingAccounts(int $tenant): array
    {
        if ($tenant < 1) {
            return [];
        }
        try {
            $st = $this->pdo->prepare(
                'SELECT u.id, e.email_normalized FROM auth_users u'
                . ' INNER JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id'
                . ' WHERE u.tenant_id = ? AND (u.password_hash IS NULL OR u.password_hash = ?) ORDER BY u.id LIMIT 200'
            );
            $st->execute([$tenant, '']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }

        return array_map(static fn (array $r): array => ['auth_user_id' => (int) $r['id'], 'email' => (string) $r['email_normalized']], $rows);
    }
}


/** Intern: rullar tillbaka aktiveringen. Bär inget värde. */
final class FlowAccountInviteRejected extends RuntimeException
{
}
