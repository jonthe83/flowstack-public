<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * State-tabellen för M365-samtycket (Mejlkonton PR3b), egen liten fil så att schemaregistret inte laddar flödet.
 * Bara sha256(state) sparas. Egen tabell eftersom callbacken inte känner tenanten förrän state slagits upp, och samma tabell
 * räknar hastighetsgränsen. Två steg per samtycke: fas 1 (adminconsent, guid '') och fas 2 (inloggning hos Microsoft, guid satt
 * av fas 1; beviset att den som godkände också hör till den Entra-tenanten).
 */
const FLOW_M365_CONSENT_TTL = 900;

final class FlowM365ConsentStates
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS mail_consent_states (
                    state_hash VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    tenant_id INT NOT NULL,
                    person_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    guid VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                    created_at DATETIME NOT NULL,
                    expires_at DATETIME NOT NULL,
                    used_at DATETIME NULL,
                    PRIMARY KEY (state_hash),
                    KEY mail_consent_states_tenant (tenant_id, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_consent_states (
                state_hash TEXT NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                person_id TEXT NOT NULL,
                guid TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                used_at TEXT NULL
            )'
        );
    }

    /** Antal begin (fas 1) senaste timmen för tenanten. */
    public function recent(int $tenant, int $now): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM mail_consent_states WHERE tenant_id = ? AND guid = '' AND created_at >= ?");
        $st->execute([$tenant, gmdate('Y-m-d H:i:s', $now - 3600)]);

        return (int) $st->fetchColumn();
    }

    /** $guid tom = fas 1; satt = fas 2 (bunden till just den Entra-tenanten). */
    public function add(int $tenant, string $personId, string $hash, int $now, string $guid = ''): void
    {
        $this->pdo->prepare('INSERT INTO mail_consent_states (state_hash, tenant_id, person_id, guid, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$hash, $tenant, $personId, $guid, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + FLOW_M365_CONSENT_TTL)]);
    }

    /**
     * Förbrukar state atomärt: bara oanvänd, ej utgången och för just den här tenanten och personen. Raden raderas inte.
     * Ger radens guid ('' för fas 1) eller null när state inte kunde förbrukas.
     */
    public function consume(int $tenant, string $personId, string $hash, int $now): ?string
    {
        $st = $this->pdo->prepare('UPDATE mail_consent_states SET used_at = ? WHERE state_hash = ? AND tenant_id = ? AND person_id = ? AND used_at IS NULL AND expires_at >= ?');
        $d = gmdate('Y-m-d H:i:s', $now);
        $st->execute([$d, $hash, $tenant, $personId, $d]);
        if ($st->rowCount() !== 1) {
            return null;
        }
        $g = $this->pdo->prepare('SELECT guid FROM mail_consent_states WHERE state_hash = ? AND tenant_id = ?');
        $g->execute([$hash, $tenant]);
        $guid = $g->fetchColumn();
        $g->closeCursor();

        return is_string($guid) ? $guid : null;
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_consent_states. */
function flow_ensure_mail_consent_states(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowM365ConsentStates($pdo))->ensure();
}
