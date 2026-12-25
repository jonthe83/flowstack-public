<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL för TOTP och reservkoder (src/mfa.php): auth_users.totp_* och auth_backup_codes.
 * Hemligheten ligger bara krypterad (totp_secret, totp_pending). Reservkoder bara som HMAC. tenant_id i varje fråga.
 * SQLite (bara testharnessen) och MySQL, parametrar. Ingen JSON.
 */
final class FlowMfaRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ready(): bool
    {
        try {
            $this->pdo->query('SELECT totp_secret, totp_pending, totp_confirmed_at, totp_last_step, service_account FROM auth_users WHERE 1 = 0')->closeCursor();
            $this->pdo->query('SELECT id, tenant_id, auth_user_id, code_hash, used_at, created_at FROM auth_backup_codes WHERE 1 = 0')->closeCursor();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Kontot med lösenords- och TOTP-läget.
     *
     * @return array{id:int,tenant_id:int,hash:string,email:string,password_hash:string,login_email:string,totp_secret:string,totp_pending:string,totp_confirmed_at:?string,totp_last_step:?int,service_account:bool}|null
     */
    public function account(int $tenant, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.tenant_id, u.hash, u.email, u.password_hash, u.totp_secret, u.totp_pending, u.totp_confirmed_at, u.totp_last_step, u.service_account, e.email_normalized'
            . ' FROM auth_users u LEFT JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id'
            . ' WHERE u.id = ? AND u.tenant_id = ? LIMIT 1'
        );
        $stmt->execute([$userId, $tenant]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        $confirmed = trim((string) ($row['totp_confirmed_at'] ?? ''));

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'hash' => (string) $row['hash'],
            'email' => (string) $row['email'],
            'password_hash' => (string) ($row['password_hash'] ?? ''),
            'login_email' => (string) ($row['email_normalized'] ?? ''),
            'totp_secret' => (string) ($row['totp_secret'] ?? ''),
            'totp_pending' => (string) ($row['totp_pending'] ?? ''),
            'totp_confirmed_at' => $confirmed !== '' ? $confirmed : null,
            'totp_last_step' => $row['totp_last_step'] === null ? null : (int) $row['totp_last_step'],
            'service_account' => (int) ($row['service_account'] ?? 0) === 1,
        ];
    }

    /** Sparar en ny väntande (krypterad) hemlighet. */
    public function setPending(int $tenant, int $userId, string $sealed): bool
    {
        $stmt = $this->pdo->prepare('UPDATE auth_users SET totp_pending = ? WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$sealed, $userId, $tenant]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Den väntande hemligheten blir kontots, i en transaktion med nya reservkoder (gamla tas bort).
     * False när den väntande hemligheten har bytts under tiden, eller (utan $replace) när kontot redan har MFA.
     *
     * @param list<string> $codeHashes
     */
    public function confirm(int $tenant, int $userId, string $sealedPending, int $step, array $codeHashes, string $now, bool $replace): bool
    {
        return (bool) flow_pdo_transaction($this->pdo, function (PDO $tx) use ($tenant, $userId, $sealedPending, $step, $codeHashes, $now, $replace): bool {
            $sql = 'UPDATE auth_users SET totp_secret = totp_pending, totp_pending = NULL, totp_confirmed_at = ?, totp_last_step = ?'
                . ' WHERE id = ? AND tenant_id = ? AND totp_pending = ?' . ($replace ? '' : ' AND totp_confirmed_at IS NULL');
            $up = $tx->prepare($sql);
            $up->execute([$now, $step, $userId, $tenant, $sealedPending]);
            if ($up->rowCount() !== 1) {
                return false;
            }
            $tx->prepare('DELETE FROM auth_backup_codes WHERE tenant_id = ? AND auth_user_id = ?')->execute([$tenant, $userId]);
            $ins = $tx->prepare('INSERT INTO auth_backup_codes (tenant_id, auth_user_id, code_hash, used_at, created_at) VALUES (?, ?, ?, NULL, ?)');
            foreach ($codeHashes as $hash) {
                $ins->execute([$tenant, $userId, $hash, $now]);
            }

            return true;
        });
    }

    /** Tar ett tidssteg i bruk. False när steget (eller ett senare) redan använts: samma kod går inte att spela upp igen. */
    public function useStep(int $tenant, int $userId, int $step): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_users SET totp_last_step = ? WHERE id = ? AND tenant_id = ? AND totp_confirmed_at IS NOT NULL'
            . ' AND (totp_last_step IS NULL OR totp_last_step < ?)'
        );
        $stmt->execute([$step, $userId, $tenant, $step]);

        return $stmt->rowCount() === 1;
    }

    /** Förbrukar en reservkod. False när den inte finns eller redan använts. */
    public function useBackup(int $tenant, int $userId, string $codeHash, string $now): bool
    {
        $stmt = $this->pdo->prepare('UPDATE auth_backup_codes SET used_at = ? WHERE tenant_id = ? AND auth_user_id = ? AND code_hash = ? AND used_at IS NULL');
        $stmt->execute([$now, $tenant, $userId, $codeHash]);

        return $stmt->rowCount() === 1;
    }

    public function backupLeft(int $tenant, int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_backup_codes WHERE tenant_id = ? AND auth_user_id = ? AND used_at IS NULL');
        $stmt->execute([$tenant, $userId]);
        $n = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $n;
    }
}
