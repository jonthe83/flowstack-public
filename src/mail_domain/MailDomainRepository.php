<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Enda SQL för mail_domain_setup. Parametrar, MySQL och SQLite. Tabellen skapas av flow_ensure_mail_domain_setup() (bara när schema_ddl tillåter). */
final class FlowMailDomainRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        if (!function_exists('flow_schema_ddl_allowed') || flow_schema_ddl_allowed()) {
            flow_ensure_mail_domain_setup($this->pdo, (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        }
    }

    /** Idempotent: finns raden görs inget. @return bool true när en rad lades till */
    public function queue(int $tenant, string $domain): bool
    {
        if ($this->find($tenant, $domain) !== null) {
            return false;
        }
        $now = flow_now();
        try {
            $this->pdo->prepare('INSERT INTO mail_domain_setup (tenant_id, domain, status, created_at, updated_at) VALUES (?, ?, \'queued\', ?, ?)')->execute([$tenant, $domain, $now, $now]);
        } catch (PDOException) {
            return false; // samtidig körning hann före (unik nyckel)
        }

        return true;
    }

    /** @return array<string,mixed>|null */
    public function find(int $tenant, string $domain): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mail_domain_setup WHERE tenant_id = ? AND domain = ?');
        $st->execute([$tenant, $domain]);
        $r = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($r) ? $r : null;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM mail_domain_setup ORDER BY tenant_id, domain')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Nästa att köra: äldst uppdaterad som inte är klar. */
    public function next(): ?array
    {
        $r = $this->pdo->query('SELECT * FROM mail_domain_setup WHERE status <> \'done\' ORDER BY updated_at, id LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        return is_array($r) ? $r : null;
    }

    /** @param array{status:string,last_step:string,last_error:string,dkim_tokens?:string,dmarc_policy?:string} $f */
    public function save(int $tenant, string $domain, array $f): void
    {
        // Fast sats. null i dkim_tokens/dmarc_policy = oförändrat (COALESCE).
        $this->pdo->prepare('UPDATE mail_domain_setup SET status = ?, last_step = ?, last_error = ?, dkim_tokens = COALESCE(?, dkim_tokens), dmarc_policy = COALESCE(?, dmarc_policy), updated_at = ? WHERE tenant_id = ? AND domain = ?')
            ->execute([$f['status'], $f['last_step'], mb_substr($f['last_error'], 0, 255), $f['dkim_tokens'] ?? null, $f['dmarc_policy'] ?? null, flow_now(), $tenant, $domain]);
    }
}
