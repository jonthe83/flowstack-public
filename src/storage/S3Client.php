<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/S3Signer.php';

/**
 * HTTP mot S3 (path-style: https://<endpoint>/<bucket>/<nyckel>). Känner inte till kunder: bara FlowObjectStorage anropar den.
 *
 * Tidsgränser: 3 s anslutning, 8 s per försök, 10 s totalt, högst ett omförsök vid 5xx eller avbrott. Svarar S3 inte då heller
 * hoppas alla anrop över i 60 s, så att ett avbrott aldrig kostar väntetid per bilaga.
 *
 * Test: $GLOBALS['FLOW_S3_HTTP'] = fn(string $method, string $url, array $headers, string $body, int $timeout): array{code:int, body?:string, size?:int}.
 */
final class FlowS3Client
{
    private const CONNECT_SECONDS = 3;
    private const ATTEMPT_SECONDS = 8;
    private const TOTAL_SECONDS = 10;
    private const DOWN_SECONDS = 60;

    private FlowS3Signer $signer;
    private string $host;

    /** @param array{endpoint:string, region:string, access_key:string, secret_key:string} $cfg från flow_s3_config() */
    public function __construct(array $cfg)
    {
        $this->host = substr($cfg['endpoint'], strlen('https://'));
        $this->signer = new FlowS3Signer($cfg['access_key'], $cfg['secret_key'], $cfg['region']);
    }

    private static function uri(string $bucket, string $key): string
    {
        return '/' . implode('/', array_map('rawurlencode', explode('/', $bucket . '/' . $key)));
    }

    /**
     * code 0 = inget svar (avbrott, tidsgräns, avstängt i test och isolering).
     * $until (microtime) är anroparens egen sluttid: inget försök får pågå efter den.
     *
     * @return array{code:int, body:string, size:int, too_big:bool}
     */
    public function request(string $method, string $bucket, string $key, string $body = '', int $maxBytes = 65536, float $until = INF): array
    {
        $res = ['code' => 0, 'body' => '', 'size' => 0, 'too_big' => false];
        if ((float) ($GLOBALS['_FLOW_S3_DOWN_UNTIL'] ?? 0) > microtime(true)) {
            return $res;
        }
        $uri = self::uri($bucket, $key);
        $deadline = min($until, microtime(true) + self::TOTAL_SECONDS);
        for ($try = 0; $try < 2; $try++) {
            $left = (int) floor($deadline - microtime(true));
            if ($left < 1) {
                break;
            }
            $headers = $this->signer->headers($method, $this->host, $uri, $body, gmdate('Ymd\THis\Z'), $method === 'PUT' ? ['content-type' => 'application/octet-stream'] : []);
            $res = $this->http($method, 'https://' . $this->host . $uri, $headers, $body, $maxBytes, min(self::ATTEMPT_SECONDS, $left));
            if ($res['too_big'] || ($res['code'] > 0 && $res['code'] < 500)) {
                return $res;
            }
        }
        $GLOBALS['_FLOW_S3_DOWN_UNTIL'] = microtime(true) + self::DOWN_SECONDS;

        return $res;
    }

    public function presignGet(string $bucket, string $key, int $ttl): string
    {
        // Alltid nedladdning: bucketens värd får aldrig visa en kunds html eller svg i webbläsaren.
        return $this->signer->presignGet($this->host, self::uri($bucket, $key), $ttl, gmdate('Ymd\THis\Z'), ['response-content-disposition' => 'attachment']);
    }

    /**
     * @param list<string> $headers
     * @return array{code:int, body:string, size:int, too_big:bool}
     */
    private function http(string $method, string $url, array $headers, string $body, int $maxBytes, int $timeout): array
    {
        $none = ['code' => 0, 'body' => '', 'size' => 0, 'too_big' => false];
        $fn = $GLOBALS['FLOW_S3_HTTP'] ?? null;
        if (is_callable($fn)) {
            $out = $fn($method, $url, $headers, $body, $timeout);
            $got = (string) ($out['body'] ?? '');
            if (strlen($got) > $maxBytes) {
                return ['code' => (int) ($out['code'] ?? 0), 'too_big' => true] + $none;
            }

            return ['code' => (int) ($out['code'] ?? 0), 'body' => $got, 'size' => (int) ($out['size'] ?? strlen($got)), 'too_big' => false];
        }
        if (!function_exists('flow_integration_locked') || flow_integration_locked() || !function_exists('curl_init')) {
            return $none;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return $none;
        }
        $buf = '';
        $big = false;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_SECONDS, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf, &$big, $maxBytes): int {
                if (strlen($buf) + strlen($chunk) > $maxBytes) {
                    $big = true;

                    return 0; // avbryter överföringen
                }
                $buf .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = flow_isolation_curl_exec($ch, 's3');
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $size = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        curl_close($ch);
        if ($big) {
            return ['code' => $code, 'too_big' => true] + $none;
        }

        // Avbruten efter rubrikerna: koden är 200 men kroppen är stympad. Räknas som inget svar.
        return $ok === false ? $none : ['code' => $code, 'body' => $buf, 'size' => max(0, $size), 'too_big' => false];
    }
}
