<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/ApiRepository.php';

/**
 * Personliga API-nycklar (Bearer) för /api/v1. Flowstack core, per kund (tenant_id), inget kundspecifikt.
 * Nyckeln är «fsk_live_» + 48 slumpade hextecken. Databasen får bara prefixet (16 första tecknen) och SHA-256 av hela nyckeln,
 * aldrig klartext. Klartexten visas en gång när nyckeln skapas. Fas 1: bara scopes read och write. Skarpa kundutskick och
 * Fortnox-skrivning finns inte som scope och kan inte beviljas.
 */

const FLOW_API_KEY_PREFIX = 'fsk_live_';
const FLOW_API_KEY_SCOPES = ['read', 'write'];
const FLOW_API_KEY_MAX_ACTIVE = 25;

/** Repositoryt på den delade PDO:n. Tabellerna skapas en gång per förfrågan när appen får. */
function flow_api_repo(): FlowApiRepository
{
    static $ensured = null;
    $pdo = flow_store()->pdo();
    $repo = new FlowApiRepository($pdo);
    if ($ensured !== $pdo) {
        $repo->ensure();
        $ensured = $pdo;
    }

    return $repo;
}

/** Rå nyckel: «fsk_live_» + 48 hextecken (24 slumpbytes från CSPRNG). */
function flow_api_key_generate(): string
{
    return FLOW_API_KEY_PREFIX . bin2hex(random_bytes(24));
}

function flow_api_key_hash(string $raw): string
{
    return hash('sha256', $raw);
}

function flow_api_key_prefix(string $raw): string
{
    return substr($raw, 0, 16);
}

/** Har texten nyckelns form? Prövas före varje uppslag så att skräp aldrig når databasen. */
function flow_api_key_format_ok(string $raw): bool
{
    return preg_match('/\Afsk_live_[0-9a-f]{48}\z/', $raw) === 1;
}

/**
 * Rensar scopes: bara read och write, unika, i fast ordning. Okänt scope (till exempel send eller fortnox) ger null,
 * och tom lista ger null.
 *
 * @param mixed $scopes
 * @return list<string>|null
 */
function flow_api_scopes_normalize(mixed $scopes): ?array
{
    if (!is_array($scopes)) {
        return null;
    }
    $seen = [];
    foreach ($scopes as $s) {
        if (!is_string($s) || !in_array($s, FLOW_API_KEY_SCOPES, true)) {
            return null;
        }
        $seen[$s] = true;
    }
    $out = array_values(array_filter(FLOW_API_KEY_SCOPES, static fn (string $s): bool => isset($seen[$s])));

    return $out === [] ? null : $out;
}

/** Utgångsdatum «Y-m-d» eller «Y-m-d H:i:s» till «Y-m-d H:i:s» (datum utan tid gäller hela dagen). Null vid fel eller dåtid. */
function flow_api_expiry_normalize(?string $input): ?string
{
    $input = trim((string) $input);
    if ($input === '') {
        return null;
    }
    $tz = new DateTimeZone(FLOW_TZ);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $input, $tz);
    if ($dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $input) {
        $dt = $dt->setTime(23, 59, 59);
    } else {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $input, $tz);
        if (!$dt instanceof DateTimeImmutable || $dt->format('Y-m-d H:i:s') !== $input) {
            return null;
        }
    }
    $out = $dt->format('Y-m-d H:i:s');

    return $out > flow_now() ? $out : null;
}

/**
 * Skapar en nyckel åt användaren. Klartexten finns bara i det här svaret.
 *
 * @param mixed $scopes
 * @return array{ok: true, key: string, prefix: string, scopes: list<string>, expires_at: ?string}|array{ok: false, error: string}
 */
function flow_api_key_create(int $tenant, int $userId, string $label, mixed $scopes, ?string $expires = null): array
{
    $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label));
    if ($tenant < 1 || $userId < 1) {
        return ['ok' => false, 'error' => 'Ogiltig användare.'];
    }
    if ($label === '' || mb_strlen($label) > 120) {
        return ['ok' => false, 'error' => 'Etiketten krävs och får vara högst 120 tecken.'];
    }
    $norm = flow_api_scopes_normalize($scopes);
    if ($norm === null) {
        return ['ok' => false, 'error' => 'Välj read och/eller write. Andra behörigheter finns inte i Fas 1.'];
    }
    $expiresAt = null;
    if (trim((string) $expires) !== '') {
        $expiresAt = flow_api_expiry_normalize($expires);
        if ($expiresAt === null) {
            return ['ok' => false, 'error' => 'Utgångsdatumet måste vara ett framtida datum.'];
        }
    }
    $repo = flow_api_repo();
    $raw = flow_api_key_generate();
    // Gränsen kontrolleras atomiskt i själva insättningen (ingen separat count som kan springas om).
    if (!$repo->insertKeyIfUnderLimit($tenant, $userId, $label, flow_api_key_prefix($raw), flow_api_key_hash($raw), $norm, flow_now(), $expiresAt, FLOW_API_KEY_MAX_ACTIVE)) {
        return ['ok' => false, 'error' => 'Högst ' . FLOW_API_KEY_MAX_ACTIVE . ' aktiva nycklar. Återkalla en först.'];
    }

    return ['ok' => true, 'key' => $raw, 'prefix' => flow_api_key_prefix($raw), 'scopes' => $norm, 'expires_at' => $expiresAt];
}

/** 'aktiv', 'utgången' eller 'återkallad' för en nyckelrad. @param array<string, mixed> $row */
function flow_api_key_status(array $row, ?string $now = null): string
{
    $now ??= flow_now();
    if (!empty($row['revoked_at'])) {
        return 'återkallad';
    }
    if (!empty($row['expires_at']) && (string) $row['expires_at'] <= $now) {
        return 'utgången';
    }

    return 'aktiv';
}

/**
 * Kundens nycklar utan hash, med status och scopes som lista. $userId null = alla i kunden (bara admin ska be om det).
 *
 * @return list<array<string, mixed>>
 */
function flow_api_key_list(int $tenant, ?int $userId): array
{
    $now = flow_now();
    $out = [];
    foreach (flow_api_repo()->listKeys($tenant, $userId) as $row) {
        $scopes = json_decode((string) ($row['scopes'] ?? '[]'), true);
        $row['scopes'] = is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [];
        $row['status'] = flow_api_key_status($row, $now);
        $out[] = $row;
    }

    return $out;
}

/** Återkallar nyckeln. Bara inom kunden (och användaren när $userId är satt): en annan kunds nyckel träffas aldrig. */
function flow_api_key_revoke(int $tenant, int $keyId, ?int $userId = null): bool
{
    if ($tenant < 1 || $keyId < 1) {
        return false;
    }

    return flow_api_repo()->revokeKey($tenant, $keyId, $userId, flow_now());
}

/** Tar bort nyckeln permanent ur listan. Bara inom kunden (och användaren när $userId är satt). */
function flow_api_key_delete(int $tenant, int $keyId, ?int $userId = null): bool
{
    if ($tenant < 1 || $keyId < 1) {
        return false;
    }

    return flow_api_repo()->deleteKey($tenant, $keyId, $userId);
}

/**
 * Prövar en rå nyckel: rätt form, finns, inte återkallad, inte utgången. Jämförelsen av hashen är tidssäker.
 * Raden returneras med scopes som lista. Null för allt som inte är en giltig nyckel (ingen orsak, så att svaret inte läcker).
 *
 * @return array<string, mixed>|null
 */
function flow_api_key_validate(string $raw): ?array
{
    if (!flow_api_key_format_ok($raw)) {
        return null;
    }
    $hash = flow_api_key_hash($raw);
    $row = flow_api_repo()->findKeyByHash($hash);
    if ($row === null || !hash_equals((string) $row['key_hash'], $hash)) {
        return null;
    }
    if (flow_api_key_status($row) !== 'aktiv') {
        return null;
    }
    $scopes = json_decode((string) ($row['scopes'] ?? '[]'), true);
    $row['scopes'] = flow_api_scopes_normalize($scopes) ?? [];
    unset($row['key_hash']);

    return $row;
}
