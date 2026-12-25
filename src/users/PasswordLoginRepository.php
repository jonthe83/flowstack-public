<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL för e-post + lösenord (src/password_login.php): auth_users.password_hash,
 * auth_login_emails (unik inloggningsadress per konto) och auth_password_resets (bara SHA-256 av token).
 * Läser över alla tenants med flit: på en delad värd avgör kontot kunden. auth_users är inte en tenant-tabell i spärren.
 * SQLite (bara testharnessen) och MySQL, parametrar. Ingen JSON. Inget utskick. Inga lösenord eller token i klartext.
 */
final class FlowPasswordLoginRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Kolumnerna och tabellerna finns. False när något saknas (före migreringen). */
    public function ready(): bool
    {
        try {
            $this->pdo->query('SELECT password_hash, password_set_at FROM auth_users WHERE 1 = 0')->closeCursor();
            $this->pdo->query('SELECT email_normalized, auth_user_id, tenant_id FROM auth_login_emails WHERE 1 = 0')->closeCursor();
            $this->pdo->query('SELECT token_hash, auth_user_id, tenant_id, expires_at, used_at FROM auth_password_resets WHERE 1 = 0')->closeCursor();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Kontot med satt lösenord för inloggningsadressen, över alla tenants. Null när adressen saknas eller kontot saknar lösenord.
     *
     * @return array{id:int,tenant_id:int,hash:string,email:string,password_hash:string,login_email:string}|null
     */
    public function findByLoginEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.tenant_id, u.hash, u.email, u.password_hash, e.email_normalized FROM auth_login_emails e'
            . ' INNER JOIN auth_users u ON u.id = e.auth_user_id AND u.tenant_id = e.tenant_id'
            . ' WHERE e.email_normalized = ? AND u.password_hash IS NOT NULL AND u.password_hash <> ? LIMIT 1'
        );
        $stmt->execute([$email, '']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'hash' => (string) $row['hash'],
            'email' => (string) $row['email'],
            'password_hash' => (string) $row['password_hash'],
            'login_email' => (string) $row['email_normalized'],
        ];
    }

    /**
     * Kontot som kakan pekar på (kodens fingeravtryck) inom tenanten.
     *
     * @return array{id:int,email:string,has_password:bool,login_email:string}|null
     */
    public function accountByFingerprint(int $tenant, string $fp): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.email, u.password_hash, e.email_normalized FROM auth_users u'
            . ' LEFT JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id'
            . ' WHERE u.tenant_id = ? AND u.fp = ? LIMIT 1'
        );
        $stmt->execute([$tenant, $fp]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'has_password' => trim((string) ($row['password_hash'] ?? '')) !== '',
            'login_email' => (string) ($row['email_normalized'] ?? ''),
        ];
    }

    /**
     * Sätter lösenord och inloggningsadress för kontot i en transaktion. 'taken' när adressen hör till ett annat konto.
     *
     * @return 'ok'|'taken'|'missing'
     */
    public function setPassword(int $tenant, int $userId, string $email, string $passwordHash, string $now): string
    {
        try {
            return flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $userId, $email, $passwordHash, $now): string {
                $own = $tx->prepare('SELECT 1 FROM auth_users WHERE id = ? AND tenant_id = ?');
                $own->execute([$userId, $tenant]);
                $found = $own->fetchColumn() !== false;
                $own->closeCursor();
                if (!$found) {
                    return 'missing';
                }
                $taken = $tx->prepare('SELECT auth_user_id FROM auth_login_emails WHERE email_normalized = ?');
                $taken->execute([$email]);
                $holder = $taken->fetchColumn();
                $taken->closeCursor();
                if ($holder !== false && (int) $holder !== $userId) {
                    return 'taken';
                }
                $tx->prepare('DELETE FROM auth_login_emails WHERE auth_user_id = ?')->execute([$userId]);
                $tx->prepare('INSERT INTO auth_login_emails (email_normalized, auth_user_id, tenant_id, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([$email, $userId, $tenant, $now]);
                $tx->prepare('UPDATE auth_users SET password_hash = ?, password_set_at = ? WHERE id = ? AND tenant_id = ?')
                    ->execute([$passwordHash, $now, $userId, $tenant]);

                return 'ok';
            });
        } catch (PDOException $e) {
            // Två samtidiga försök med samma adress: primärnyckeln avgör.
            $msg = $e->getMessage();
            if ((string) ($e->errorInfo[0] ?? '') === '23000' || str_contains($msg, 'UNIQUE constraint failed') || str_contains($msg, 'Duplicate entry')) {
                return 'taken';
            }
            throw $e;
        }
    }

    /** Antal återställningar för kontot sedan $since (begränsar utskicken). */
    public function resetCountSince(int $userId, string $since): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_password_resets WHERE auth_user_id = ? AND created_at >= ?');
        $stmt->execute([$userId, $since]);
        $n = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $n;
    }

    /** Antal återställningar för hela plattformen (alla kunder) sedan $since. */
    public function resetCountAllSince(string $since): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_password_resets WHERE created_at >= ?');
        $stmt->execute([$since]);
        $n = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $n;
    }

    /** Tar bort en nyss skapad återställning (när taket nåddes samtidigt av en annan förfrågan). */
    public function deleteReset(string $tokenHash): void
    {
        $this->pdo->prepare('DELETE FROM auth_password_resets WHERE token_hash = ? AND used_at IS NULL')->execute([$tokenHash]);
    }

    /** Sparar en återställning (bara hashen av token). Gamla, utgångna rader tas bort i samma veva. */
    public function createReset(string $tokenHash, int $userId, int $tenant, string $expiresAt, string $now, string $pruneBefore): void
    {
        $this->pdo->prepare('DELETE FROM auth_password_resets WHERE expires_at < ?')->execute([$pruneBefore]);
        $this->pdo->prepare('INSERT INTO auth_password_resets (token_hash, auth_user_id, tenant_id, expires_at, used_at, created_at) VALUES (?, ?, ?, ?, NULL, ?)')
            ->execute([$tokenHash, $userId, $tenant, $expiresAt, $now]);
    }

    /**
     * Oanvänd och giltig återställning för ett konto som fortfarande har lösenord.
     *
     * @return array{auth_user_id:int,tenant_id:int,hash:string}|null
     */
    public function findReset(string $tokenHash, string $now): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.auth_user_id, r.tenant_id, u.hash FROM auth_password_resets r'
            . ' INNER JOIN auth_users u ON u.id = r.auth_user_id AND u.tenant_id = r.tenant_id'
            . ' WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at >= ? AND u.password_hash IS NOT NULL AND u.password_hash <> ? LIMIT 1'
        );
        $stmt->execute([$tokenHash, $now, '']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return ['auth_user_id' => (int) $row['auth_user_id'], 'tenant_id' => (int) $row['tenant_id'], 'hash' => (string) $row['hash']];
    }

    /** Förbrukar token och byter lösenord i en transaktion. False när token redan är använd eller har gått ut. */
    public function consumeReset(string $tokenHash, int $userId, int $tenant, string $passwordHash, string $now): bool
    {
        return (bool) flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tokenHash, $userId, $tenant, $passwordHash, $now): bool {
            $use = $tx->prepare('UPDATE auth_password_resets SET used_at = ? WHERE token_hash = ? AND auth_user_id = ? AND tenant_id = ? AND used_at IS NULL AND expires_at >= ?');
            $use->execute([$now, $tokenHash, $userId, $tenant, $now]);
            if ($use->rowCount() !== 1) {
                return false;
            }
            // Andra väntande länkar för kontot slutar gälla.
            $tx->prepare('UPDATE auth_password_resets SET used_at = ? WHERE auth_user_id = ? AND tenant_id = ? AND used_at IS NULL')
                ->execute([$now, $userId, $tenant]);
            $set = $tx->prepare('UPDATE auth_users SET password_hash = ?, password_set_at = ? WHERE id = ? AND tenant_id = ? AND password_hash IS NOT NULL AND password_hash <> ?');
            $set->execute([$passwordHash, $now, $userId, $tenant, '']);
            if ($set->rowCount() !== 1) {
                throw new RuntimeException('kontot saknar lösenord');
            }

            return true;
        });
    }
}
