<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot flow_api_keys och flow_api_audit (REST-API /api/v1). Bara prepared statements.
 * Alla frågor filtrerar på tenant_id utom findKeyByHash(): hashen är unik och bär kunden, och anroparen
 * (api_auth.php) kontrollerar att kunden är den förfrågan är bunden till.
 */
final class FlowApiRepository
{
    private const KEY_COLS = 'id, tenant_id, user_id, label, prefix, key_hash, scopes, created_at, last_used_at, expires_at, revoked_at';

    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    /** Skapar tabellerna när appen får (flow_schema_ddl_allowed). Annars gör deployens schema_runner det. */
    public function ensure(): void
    {
        if (!function_exists('flow_schema_ddl_allowed') || flow_schema_ddl_allowed()) {
            flow_ensure_api_tables($this->pdo, $this->driver());
        }
    }

    /**
     * Skapar nyckeln bara om användaren har färre än $maxActive aktiva. Kontrollen och insättningen är ett enda
     * statement (INSERT ... SELECT ... WHERE count < max), så två samtida anrop kan inte båda passera gränsen.
     * Returnerar false när gränsen är nådd.
     *
     * @param list<string> $scopes
     */
    public function insertKeyIfUnderLimit(int $tenant, int $userId, string $label, string $prefix, string $hash, array $scopes, string $now, ?string $expiresAt, int $maxActive): bool
    {
        $st = $this->pdo->prepare(
            'INSERT INTO flow_api_keys (tenant_id, user_id, label, prefix, key_hash, scopes, created_at, last_used_at, expires_at, revoked_at)'
            . ' SELECT ?, ?, ?, ?, ?, ?, ?, NULL, ?, NULL FROM (SELECT 1 AS one) AS d'
            . ' WHERE (SELECT COUNT(*) FROM flow_api_keys WHERE tenant_id = ? AND user_id = ? AND revoked_at IS NULL) < ?'
        );
        // Heltalen bindas som heltal: SQLite jämför annars COUNT(*) mot en textsträng och släpper alltid igenom.
        $vals = [$tenant, $userId, $label, $prefix, $hash, (string) json_encode(array_values($scopes)), $now, $expiresAt, $tenant, $userId, $maxActive];
        foreach ($vals as $i => $v) {
            $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $st->execute();

        return $st->rowCount() > 0;
    }

    /** Slår upp en nyckel på hash, över kundgränsen (se klasskommentaren). @return array<string, mixed>|null */
    public function findKeyByHash(string $hash): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::KEY_COLS . ' FROM flow_api_keys WHERE key_hash = ?');
        $st->execute([$hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $row : null;
    }

    /**
     * Kundens nycklar, nyast först. $userId null = hela kundens (admin), annars bara användarens. Aldrig key_hash i svaret.
     *
     * @return list<array<string, mixed>>
     */
    public function listKeys(int $tenant, ?int $userId, int $limit = 200): array
    {
        $sql = 'SELECT id, tenant_id, user_id, label, prefix, scopes, created_at, last_used_at, expires_at, revoked_at FROM flow_api_keys WHERE tenant_id = ?';
        $params = [$tenant];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $sql .= ' ORDER BY id DESC' . flow_sql_limit_clause(max(1, $limit), 0);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Antal aktiva (ej återkallade) nycklar för användaren. */
    public function countActive(int $tenant, int $userId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM flow_api_keys WHERE tenant_id = ? AND user_id = ? AND revoked_at IS NULL');
        $st->execute([$tenant, $userId]);

        return (int) $st->fetchColumn();
    }

    /** Återkallar (sätter revoked_at). Filtret på tenant_id (och användare) gör att en annan kunds nyckel aldrig träffas. */
    public function revokeKey(int $tenant, int $keyId, ?int $userId, string $now): bool
    {
        $sql = 'UPDATE flow_api_keys SET revoked_at = ? WHERE id = ? AND tenant_id = ? AND revoked_at IS NULL';
        $params = [$now, $keyId, $tenant];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->rowCount() > 0;
    }

    /** Tar bort nyckeln permanent ur listan. Filtret på tenant_id (och användare) gör att en annan kunds nyckel aldrig träffas. */
    public function deleteKey(int $tenant, int $keyId, ?int $userId): bool
    {
        $sql = 'DELETE FROM flow_api_keys WHERE id = ? AND tenant_id = ?';
        $params = [$keyId, $tenant];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->rowCount() > 0;
    }

    /** Sätter last_used_at bara om den är äldre än $before (throttling, ett skriv per nyckel och intervall). */
    public function touchKey(int $tenant, int $keyId, string $now, string $before): bool
    {
        $st = $this->pdo->prepare(
            'UPDATE flow_api_keys SET last_used_at = ? WHERE id = ? AND tenant_id = ? AND (last_used_at IS NULL OR last_used_at < ?)'
        );
        $st->execute([$now, $keyId, $tenant, $before]);

        return $st->rowCount() > 0;
    }

    /** Användaren som nyckeln hör till, med tenant-filter. @return array{id: int, email: string, label: string}|null */
    public function userRow(int $tenant, int $userId): ?array
    {
        $st = $this->pdo->prepare('SELECT id, email, label FROM auth_users WHERE id = ? AND tenant_id = ?');
        $st->execute([$userId, $tenant]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        return ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'label' => trim((string) $row['label'])];
    }

    /**
     * Visningsnamn (etikett, annars e-post) för användar-id i kunden, med tenant-filter. För nyckellistan i Inställningar.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function userNames(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare(
            'SELECT id, email, label FROM auth_users WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $st->execute(array_merge([$tenant], $ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $email = trim((string) $row['email']);
            $label = trim((string) $row['label']);
            if ($email !== '') {
                $out[(int) $row['id']] = $email;
            } elseif (preg_match('/\bemail=([^,\s]+)/i', $label, $m) === 1) {
                $out[(int) $row['id']] = trim($m[1]);
            } else {
                $out[(int) $row['id']] = $label;
            }
        }

        return $out;
    }

    public function insertAudit(int $tenant, int $userId, string $keyPrefix, string $method, string $path, int $status, string $targetType, string $targetId, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO flow_api_audit (tenant_id, user_id, key_prefix, method, path, status_code, target_type, target_id, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenant, $userId, $keyPrefix, $method, $path, $status, $targetType, $targetId, $now]);
    }

    /** Kundens senaste auditrader (nyast först). @return list<array<string, mixed>> */
    public function recentAudit(int $tenant, int $limit = 50): array
    {
        $st = $this->pdo->prepare(
            'SELECT id, tenant_id, user_id, key_prefix, method, path, status_code, target_type, target_id, created_at'
            . ' FROM flow_api_audit WHERE tenant_id = ? ORDER BY id DESC' . flow_sql_limit_clause(max(1, $limit), 0)
        );
        $st->execute([$tenant]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
