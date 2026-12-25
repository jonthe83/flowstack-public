<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL för beviset på godkända villkor (src/villkor.php): auth_terms_accepted.
 * Bara användar-id (aldrig e-post), tenant_id, version och tid. Ingen IP. tenant_id i varje fråga.
 */
final class FlowVillkorRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Additiv och idempotent. Samma mönster som övriga flow_ensure_*, men lokal så att ensure inte hamnar i request-kod för alla. */
    public function ensure(): void
    {
        flow_ensure_auth_terms_accepted($this->pdo, $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    }

    public function record(int $tenantId, int $userId, string $version, string $acceptedAt): void
    {
        if ($tenantId < 1 || $userId < 1) {
            return;
        }
        $this->pdo->prepare('INSERT INTO auth_terms_accepted (tenant_id, auth_user_id, terms_version, accepted_at) VALUES (?, ?, ?, ?)')
            ->execute([$tenantId, $userId, $version, $acceptedAt]);
    }

    /** @return list<array{auth_user_id:int,terms_version:string,accepted_at:string}> */
    public function forTenant(int $tenantId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare('SELECT auth_user_id, terms_version, accepted_at FROM auth_terms_accepted WHERE tenant_id = ? ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit)));
        $stmt->execute([$tenantId]);

        return array_map(static fn (array $r): array => ['auth_user_id' => (int) $r['auth_user_id'], 'terms_version' => (string) $r['terms_version'], 'accepted_at' => (string) $r['accepted_at']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
