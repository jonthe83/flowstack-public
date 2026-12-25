<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/mail_transport/ses.php'; // flow_aws_sigv4_signature
require_once __DIR__ . '/http.php';

/** SES v2 REST (identiteter): hämta, skapa med Easy DKIM och slå på Custom MAIL FROM. Aldrig utskick. Saknas nycklar görs inget anrop. */
final class FlowSesIdentityClient
{
    public function __construct(private string $access, private string $secret, private string $region)
    {
    }

    public static function fromSecrets(): self
    {
        $c = flow_mail_domain_secret('ses-admin.json', 'ses_admin');
        $region = strtolower(trim((string) ($c['region'] ?? 'eu-north-1')));

        return new self(trim((string) ($c['access_key_id'] ?? '')), trim((string) ($c['secret_access_key'] ?? '')), preg_match('/^[a-z]{2}-[a-z]+-\d+$/', $region) === 1 ? $region : 'eu-north-1');
    }

    public function available(): bool
    {
        return $this->access !== '' && $this->secret !== '';
    }

    public function region(): string
    {
        return $this->region;
    }

    /** @return array{code:int, json:array<string,mixed>} code 0 = inget svar eller inga nycklar */
    private function call(string $method, string $path, ?array $payload): array
    {
        if (!$this->available()) {
            return ['code' => 0, 'json' => []];
        }
        $host = 'email.' . $this->region . '.amazonaws.com';
        $body = $payload === null ? '' : (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $amz = flow_ses_amz_date();
        $signed = ['content-type' => 'application/json', 'host' => $host, 'x-amz-content-sha256' => hash('sha256', $body), 'x-amz-date' => $amz];
        $sig = flow_aws_sigv4_signature($method, $path, '', $signed, $body, $this->secret, $this->region, 'ses', $amz);
        $headers = [
            'Content-Type: application/json', 'Host: ' . $host, 'X-Amz-Date: ' . $amz, 'X-Amz-Content-Sha256: ' . $signed['x-amz-content-sha256'],
            'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->access . '/' . substr($amz, 0, 8) . '/' . $this->region . '/ses/aws4_request, SignedHeaders=' . implode(';', array_keys($signed)) . ', Signature=' . $sig,
        ];
        $res = flow_mail_domain_http($method, 'https://' . $host . $path, $headers, $body);
        $json = json_decode((string) ($res['body'] ?? ''), true);

        return ['code' => (int) ($res['code'] ?? 0), 'json' => is_array($json) ? $json : []];
    }

    /** @return array{code:int, json:array<string,mixed>} 200 finns, 404 saknas */
    public function get(string $domain): array
    {
        return $this->call('GET', '/v2/email/identities/' . $domain, null);
    }

    /** @return array{code:int, json:array<string,mixed>} */
    public function create(string $domain): array
    {
        return $this->call('POST', '/v2/email/identities', ['EmailIdentity' => $domain, 'DkimSigningAttributes' => ['NextSigningKeyLength' => 'RSA_2048_BIT']]);
    }

    /** @return array{code:int, json:array<string,mixed>} */
    public function putMailFrom(string $domain): array
    {
        return $this->call('PUT', '/v2/email/identities/' . $domain . '/mail-from', ['MailFromDomain' => 'mail.' . $domain, 'BehaviorOnMxFailure' => 'USE_DEFAULT_VALUE']);
    }
}
