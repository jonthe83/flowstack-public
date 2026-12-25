<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SigV4 för tjänsten s3. Samma beräkning som flow_aws_sigv4_signature (src/mail_transport/ses.php, rörs inte), men med
 * kroppens hash som parameter: en signerad adress kräver UNSIGNED-PAYLOAD.
 */
final class FlowS3Signer
{
    public function __construct(private string $accessKey, private string $secretKey, private string $region)
    {
    }

    /** @param array<string, string> $headers namn med gemener => värde */
    private function signature(string $method, string $uri, string $query, array $headers, string $payloadHash, string $amzDate): string
    {
        ksort($headers);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ':' . trim($value) . "\n";
        }
        $canonical = implode("\n", [$method, $uri, $query, $lines, implode(';', array_keys($headers)), $payloadHash]);
        $toSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $this->scope($amzDate) . "\n" . hash('sha256', $canonical);
        $key = 'AWS4' . $this->secretKey;
        foreach ([substr($amzDate, 0, 8), $this->region, 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return hash_hmac('sha256', $toSign, $key);
    }

    private function scope(string $amzDate): string
    {
        return substr($amzDate, 0, 8) . '/' . $this->region . '/s3/aws4_request';
    }

    /**
     * Rubriker för anropet, inklusive Authorization. Får aldrig loggas.
     *
     * @param array<string, string> $headers extra rubriker som signeras (gemener), t.ex. content-type
     * @return list<string>
     */
    public function headers(string $method, string $host, string $uri, string $body, string $amzDate, array $headers = []): array
    {
        $hash = hash('sha256', $body);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $amzDate] + $headers;
        ksort($headers);
        $sig = $this->signature($method, $uri, '', $headers, $hash, $amzDate);
        $out = [];
        foreach ($headers as $name => $value) {
            $out[] = $name . ': ' . $value;
        }
        $out[] = 'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $this->scope($amzDate)
            . ',SignedHeaders=' . implode(';', array_keys($headers)) . ',Signature=' . $sig;

        return $out;
    }

    /** @param array<string, string> $extra extra frågeparametrar, t.ex. response-content-disposition */
    public function presignGet(string $host, string $uri, int $ttl, string $amzDate, array $extra = []): string
    {
        $params = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->accessKey . '/' . $this->scope($amzDate),
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $ttl,
            'X-Amz-SignedHeaders' => 'host',
        ] + $extra;
        ksort($params);
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return 'https://' . $host . $uri . '?' . $query . '&X-Amz-Signature='
            . $this->signature('GET', $uri, $query, ['host' => $host], 'UNSIGNED-PAYLOAD', $amzDate);
    }
}
