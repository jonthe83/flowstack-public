<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot flow_oauth_clients, flow_oauth_codes och flow_oauth_tokens (OAuth 2.1 för /api/mcp).
 * Bara prepared statements. Alla frågor filtrerar på tenant_id utom uppslag på hash (findCodeByHash, findTokenByHash):
 * hashen är unik och bär kunden, och anroparna (oauth_service.php, api_auth.php) kontrollerar att kunden är den förfrågan
 * är bunden till. Koder och tokens lagras bara som SHA-256-hash, aldrig klartext.
 */
final class FlowOAuthRepository
{
    private const CODE_COLS = 'id, code_hash, client_id, tenant_id, user_id, redirect_uri, code_challenge, code_challenge_method, scopes, family_id, expires_at, used_at, created_at';
    private const TOKEN_COLS = 'id, token_hash, token_type, token_prefix, family_id, client_id, tenant_id, user_id, scopes, expires_at, last_used_at, used_at, revoked_at, created_at';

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
            flow_ensure_oauth_tables($this->pdo, $this->driver());
        }
    }

    // --- Klienter (DCR)

    /**
     * @param list<string> $redirectUris
     * @param list<string> $grantTypes
     * @param list<string> $responseTypes
     */
    public function insertClient(string $clientId, string $name, array $redirectUris, array $grantTypes, array $responseTypes, string $ipHash, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO flow_oauth_clients (client_id, client_name, redirect_uris, grant_types, response_types, token_endpoint_auth_method, created_ip_hash, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $clientId, $name, (string) json_encode(array_values($redirectUris), JSON_UNESCAPED_SLASHES), (string) json_encode(array_values($grantTypes)),
            (string) json_encode(array_values($responseTypes)), 'none', $ipHash, $now,
        ]);
    }

    /** @return array<string, mixed>|null redirect_uris, grant_types och response_types som listor */
    public function findClient(string $clientId): ?array
    {
        $st = $this->pdo->prepare('SELECT client_id, client_name, redirect_uris, grant_types, response_types, token_endpoint_auth_method, created_at FROM flow_oauth_clients WHERE client_id = ?');
        $st->execute([$clientId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        foreach (['redirect_uris', 'grant_types', 'response_types'] as $col) {
            $list = json_decode((string) $row[$col], true);
            $row[$col] = is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        }

        return $row;
    }

    /**
     * Klientnamn för id:n (visning i Inställningar).
     *
     * @param list<string> $ids
     * @return array<string, string>
     */
    public function clientNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $i): bool => $i !== '')));
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT client_id, client_name FROM flow_oauth_clients WHERE client_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['client_id']] = (string) $row['client_name'];
        }

        return $out;
    }

    // --- Koder

    /** @param list<string> $scopes */
    public function insertCode(string $hash, string $clientId, int $tenant, int $userId, string $redirectUri, string $challenge, array $scopes, string $familyId, string $expiresAt, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO flow_oauth_codes (code_hash, client_id, tenant_id, user_id, redirect_uri, code_challenge, code_challenge_method, scopes, family_id, expires_at, used_at, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)'
        )->execute([$hash, $clientId, $tenant, $userId, $redirectUri, $challenge, 'S256', (string) json_encode(array_values($scopes)), $familyId, $expiresAt, $now]);
    }

    /** Slår upp en kod på hash, över kundgränsen (se klasskommentaren). @return array<string, mixed>|null */
    public function findCodeByHash(string $hash): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::CODE_COLS . ' FROM flow_oauth_codes WHERE code_hash = ?');
        $st->execute([$hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $row : null;
    }

    /** Markerar koden som använd. Atomärt: bara ett av två samtida anrop får true. */
    public function markCodeUsed(int $tenant, int $id, string $now): bool
    {
        $st = $this->pdo->prepare('UPDATE flow_oauth_codes SET used_at = ? WHERE id = ? AND tenant_id = ? AND used_at IS NULL');
        $st->execute([$now, $id, $tenant]);

        return $st->rowCount() === 1;
    }

    // --- Tokens

    /** @param list<string> $scopes */
    public function insertToken(string $hash, string $type, string $prefix, string $familyId, string $clientId, int $tenant, int $userId, array $scopes, string $expiresAt, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO flow_oauth_tokens (token_hash, token_type, token_prefix, family_id, client_id, tenant_id, user_id, scopes, expires_at, last_used_at, used_at, revoked_at, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?)'
        )->execute([$hash, $type, $prefix, $familyId, $clientId, $tenant, $userId, (string) json_encode(array_values($scopes)), $expiresAt, $now]);
    }

    /** Slår upp en token på hash, över kundgränsen (se klasskommentaren). @return array<string, mixed>|null */
    public function findTokenByHash(string $hash): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::TOKEN_COLS . ' FROM flow_oauth_tokens WHERE token_hash = ?');
        $st->execute([$hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $row : null;
    }

    /** Roterar en refresh-token: markerar den använd. Atomärt, bara ett samtida anrop får true. */
    public function markRefreshUsed(int $tenant, int $id, string $now): bool
    {
        $st = $this->pdo->prepare(
            "UPDATE flow_oauth_tokens SET used_at = ? WHERE id = ? AND tenant_id = ? AND token_type = 'refresh' AND used_at IS NULL AND revoked_at IS NULL"
        );
        $st->execute([$now, $id, $tenant]);

        return $st->rowCount() === 1;
    }

    /** Återkallar alla tokens i familjen (kunden filtreras). Returnerar antalet nyligen återkallade. */
    public function revokeFamily(int $tenant, string $familyId, string $now): int
    {
        $st = $this->pdo->prepare('UPDATE flow_oauth_tokens SET revoked_at = ? WHERE family_id = ? AND tenant_id = ? AND revoked_at IS NULL');
        $st->execute([$now, $familyId, $tenant]);

        return $st->rowCount();
    }

    /** Återkallar en enskild accesstoken (kunden filtreras). */
    public function revokeToken(int $tenant, int $id, string $now): bool
    {
        $st = $this->pdo->prepare('UPDATE flow_oauth_tokens SET revoked_at = ? WHERE id = ? AND tenant_id = ? AND revoked_at IS NULL');
        $st->execute([$now, $id, $tenant]);

        return $st->rowCount() > 0;
    }

    /** Sätter last_used_at bara om den är äldre än $before (throttling, ett skriv per token och intervall). */
    public function touchToken(int $tenant, int $id, string $now, string $before): bool
    {
        $st = $this->pdo->prepare('UPDATE flow_oauth_tokens SET last_used_at = ? WHERE id = ? AND tenant_id = ? AND (last_used_at IS NULL OR last_used_at < ?)');
        $st->execute([$now, $id, $tenant, $before]);

        return $st->rowCount() > 0;
    }

    /**
     * Aktiva kopplingar (en per familj) för kunden, nyast först. $userId null = hela kundens (admin). En familj är aktiv när
     * den har en ej återkallad, ej utgången token som kan användas: en accesstoken eller en ej använd refresh-token.
     *
     * @return list<array{family_id: string, client_id: string, user_id: int, scopes: list<string>, created_at: string, last_used_at: ?string}>
     */
    public function activeFamilies(int $tenant, ?int $userId, string $now, int $limit = 200): array
    {
        $sql = 'SELECT family_id, client_id, user_id, scopes, MAX(id) AS newest FROM flow_oauth_tokens'
            . " WHERE tenant_id = ? AND revoked_at IS NULL AND expires_at > ? AND (token_type = 'access' OR used_at IS NULL)";
        $params = [$tenant, $now];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $sql .= ' GROUP BY family_id, client_id, user_id, scopes ORDER BY newest DESC' . flow_sql_limit_clause(max(1, $limit), 0);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $fams = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($fams === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $f): string => (string) $f['family_id'], $fams)));
        $st = $this->pdo->prepare(
            'SELECT family_id, MIN(created_at) AS created_at, MAX(last_used_at) AS last_used_at FROM flow_oauth_tokens WHERE tenant_id = ? AND family_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY family_id'
        );
        $st->execute(array_merge([$tenant], $ids));
        $times = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $times[(string) $row['family_id']] = $row;
        }
        $out = [];
        $seen = [];
        foreach ($fams as $f) {
            $fid = (string) $f['family_id'];
            if (isset($seen[$fid])) {
                continue;
            }
            $seen[$fid] = true;
            $scopes = json_decode((string) $f['scopes'], true);
            $out[] = [
                'family_id' => $fid,
                'client_id' => (string) $f['client_id'],
                'user_id' => (int) $f['user_id'],
                'scopes' => is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [],
                'created_at' => (string) ($times[$fid]['created_at'] ?? ''),
                'last_used_at' => isset($times[$fid]['last_used_at']) && $times[$fid]['last_used_at'] !== null ? (string) $times[$fid]['last_used_at'] : null,
            ];
        }

        return $out;
    }

    /** Återkallar en familj åt en användare (eller åt alla i kunden när $userId är null). Kunden filtreras alltid. */
    public function revokeFamilyFor(int $tenant, string $familyId, ?int $userId, string $now): bool
    {
        $sql = 'UPDATE flow_oauth_tokens SET revoked_at = ? WHERE family_id = ? AND tenant_id = ? AND revoked_at IS NULL';
        $params = [$now, $familyId, $tenant];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->rowCount() > 0;
    }

    /**
     * Namn och e-post för användar-id i kunden (tenant-filter), för listan över kopplingar i Inställningar.
     *
     * @param list<int> $ids
     * @return array<int, string> «Namn (e-post)» eller bara e-post
     */
    public function userDisplay(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT id, email, label FROM auth_users WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_merge([$tenant], $ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $label = trim((string) $row['label']);
            $email = (string) $row['email'];
            $out[(int) $row['id']] = $label !== '' && $label !== $email ? $label . ' (' . $email . ')' : $email;
        }

        return $out;
    }
}
