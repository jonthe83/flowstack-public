<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/FlowFileStorage.php'; // flow_flow_storage_key_ok
require_once __DIR__ . '/S3Config.php';
require_once __DIR__ . '/S3Client.php';

/**
 * Objektlagring för en kund i en bucket. Kunden är låst när objektet skapas och varje metod kräver att nyckeln börjar med
 * exakt tenants/<kund>/ (eller det äldre prefixet, se ownsKey). En annan kunds nyckel eller en ogiltig nyckel kastar innan något anrop görs.
 * Anroparen gör inloggnings- och behörighetskontrollen. Se docs/hetzner-s3.md.
 */
final class FlowObjectStorage
{
    public const PRESIGN_MAX_SECONDS = 120;

    public function __construct(private FlowS3Client $client, private string $bucket, private int $tenant)
    {
        if ($tenant < 1) {
            throw new InvalidArgumentException('Kund saknas för lagringen.');
        }
    }

    /**
     * Ny nyckel: tenants/<kund>/<område>/…/<slump>. Delarna är interna id:n, aldrig filnamn och aldrig värden ur en förfrågan.
     */
    public function newKey(string ...$parts): string
    {
        $key = implode('/', ['tenants', (string) $this->tenant, ...$parts, bin2hex(random_bytes(16))]);
        $this->check($key);

        return $key;
    }

    /** Kundens eget prefix: tenants/<kund>/, eller t<kund>/esign/ och t<kund>/fullmakt/ som äldre PDF:er ligger under (inga nya skrivs där). */
    public static function ownsKey(int $tenant, string $key): bool
    {
        return preg_match('#^(?:tenants/' . $tenant . '|t' . $tenant . '/(?:esign|fullmakt))/#', $key) === 1;
    }

    public function keyOk(string $key): bool
    {
        return self::ownsKey($this->tenant, $key) && !str_contains($key, "\n") && flow_flow_storage_key_ok($key);
    }

    private function check(string $key): void
    {
        if (!$this->keyOk($key)) {
            throw new InvalidArgumentException('Ogiltig lagringsnyckel.');
        }
    }

    /** $until (microtime): uppladdningen avbryts senast då. */
    public function put(string $key, string $bytes, float $until = INF): bool
    {
        $this->check($key);

        return $this->client->request('PUT', $this->bucket, $key, $bytes, until: $until)['code'] === 200;
    }

    /**
     * $until (microtime): hämtningen avbryts senast då.
     *
     * @return array{state:'ok'|'missing'|'down', bytes:string} down = försök igen senare, missing = objektet finns inte eller är för stort
     */
    public function get(string $key, int $maxBytes, float $until = INF): array
    {
        $this->check($key);
        $res = $this->client->request('GET', $this->bucket, $key, '', $maxBytes, $until);
        if ($res['code'] === 200 && !$res['too_big']) {
            return ['state' => 'ok', 'bytes' => $res['body']];
        }

        return ['state' => $res['code'] === 404 || $res['too_big'] ? 'missing' : 'down', 'bytes' => ''];
    }

    /** @return array{state:'ok'|'missing'|'down', size:int} */
    public function head(string $key): array
    {
        $this->check($key);
        $res = $this->client->request('HEAD', $this->bucket, $key);

        return ['state' => $res['code'] === 200 ? 'ok' : ($res['code'] === 404 ? 'missing' : 'down'), 'size' => $res['code'] === 200 ? $res['size'] : 0];
    }

    /** $until (microtime): raderingen avbryts senast då. */
    public function delete(string $key, float $until = INF): bool
    {
        $this->check($key);

        return in_array($this->client->request('DELETE', $this->bucket, $key, until: $until)['code'], [200, 204, 404], true);
    }

    /** Signerad adress, högst 120 s. Får bara skapas efter samma behörighetskontroll som vid nedladdning. */
    public function presignGet(string $key, int $seconds = 60): string
    {
        $this->check($key);

        return $this->client->presignGet($this->bucket, $key, max(1, min(self::PRESIGN_MAX_SECONDS, $seconds)));
    }
}

/** Lagringen för den inloggade kunden (flow_tenant_id, aldrig ur en förfrågan). Null när S3 är av. */
function flow_object_storage(string $use): ?FlowObjectStorage
{
    $cfg = flow_s3_config();
    if ($cfg === [] || !in_array($use, [FLOW_S3_ATTACHMENTS, FLOW_S3_BACKUPS], true)) {
        return null;
    }

    return new FlowObjectStorage(new FlowS3Client($cfg), $cfg[$use], flow_tenant_param());
}
