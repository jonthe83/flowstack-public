<?php

/**
 * Token, anrop och GET.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxTransportToken
{
    /** @return array{ok?:bool,status?:int,access_token?:string,refresh_token?:string,expires_in?:int,error?:string,transient?:bool} */
    private function exchangeRefreshToken(string $refresh): array
    {
        if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
            flow_kontakt_side_effect_note('fortnox');
            throw new LogicException('Fortnox är avstängt under sammanslagning och import.');
        }
        if (isset($GLOBALS['_FLOW_FORTNOX_OAUTH']) && is_callable($GLOBALS['_FLOW_FORTNOX_OAUTH'])) {
            $stub = ($GLOBALS['_FLOW_FORTNOX_OAUTH'])($refresh, $this->account);
            return is_array($stub) ? $stub : ['ok' => false, 'transient' => true, 'status' => 0];
        }
        $transport = flow_integration_run('fortnox', 'oauth', 'https://apps.fortnox.se/oauth-v1/token', function () use ($refresh) {
            $ch = curl_init('https://apps.fortnox.se/oauth-v1/token');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
                    'Content-Type: application/x-www-form-urlencoded',
                ],
                CURLOPT_POSTFIELDS => http_build_query([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $refresh,
                ]),
                CURLOPT_TIMEOUT => 25,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            // Anslutningen ligger kvar: anropet skriver eller en databasrad sparas efteråt.
            $raw = flow_isolation_curl_exec($ch, 'fortnox');
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $errstr = curl_error($ch);
            curl_close($ch);

            return ['raw' => $raw, 'code' => $code, 'errno' => $errno, 'error' => $errstr];
        }, ['raw' => false, 'code' => 0, 'errno' => 0, 'error' => '']);
        $raw = $transport['raw'] ?? false;
        $code = (int) ($transport['code'] ?? 0);
        $errno = (int) ($transport['errno'] ?? 0);
        $errstr = (string) ($transport['error'] ?? '');
        if ($raw === false || $code === 0) {
            return ['ok' => false, 'transient' => true, 'status' => 0, 'detail' => 'curl ' . $errno . ': ' . substr($errstr, 0, 120)];
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $data = [];
        }
        if ($code === 429 || $code >= 500) {
            return ['ok' => false, 'transient' => true, 'status' => $code, 'detail' => 'HTTP ' . $code . ' ' . substr((string) ($data['error'] ?? ''), 0, 60)];
        }
        $access = trim((string) ($data['access_token'] ?? ''));
        if ($code >= 400 || $access === '') {
            return [
                'ok' => false,
                'transient' => false,
                'status' => $code,
                'error' => (string) ($data['error'] ?? ''),
            ];
        }
        return [
            'ok' => true,
            'status' => $code,
            'access_token' => $access,
            'refresh_token' => trim((string) ($data['refresh_token'] ?? '')),
            'expires_in' => (int) ($data['expires_in'] ?? 3600),
        ];
    }

    private function getAccessToken(): string
    {
        if ($this->accessToken) {
            return $this->accessToken;
        }
        $this->accessToken = flow_fortnox_oauth_refresh(
            $this->account,
            fn (string $refresh): array => $this->exchangeRefreshToken($refresh)
        );
        return $this->accessToken;
    }

    /** Access-token via samma låsta refresh som alla anrop (sparar roterat token i den gemensamma källan). */
    public function refreshAccessToken(): string
    {
        return $this->getAccessToken();
    }

    /** @return array<string, mixed>|null */
    private function testLeadWrite(string $method, string $path, ?array $body): ?array
    {
        $verb = strtoupper($method);
        $pathTest = flow_fortnox_path_is_test($path);
        if ($verb === 'GET' && !$pathTest) {
            return null;
        }
        if (!in_array($verb, ['POST', 'PUT', 'DELETE', 'GET'], true)) {
            return null;
        }
        $probe = flow_fortnox_test_lead_probe(flow_fortnox_body_lead($body));
        if ($pathTest && empty($probe['test'])) {
            $probe = ['test' => true, 'reason' => 'fortnox test', 'email' => '', 'phone' => ''];
        }
        if (empty($probe['test'])) {
            return null;
        }
        flow_fortnox_log_test_skip($probe);

        return flow_fortnox_test_fake($path);
    }

    private function request(string $method, string $path, ?array $body = null, bool $retried = false): array
    {
        if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
            flow_kontakt_side_effect_note('fortnox');
            throw new LogicException('Fortnox är avstängt under sammanslagning och import.');
        }
        $skipped = $this->testLeadWrite($method, $path, $body);
        if ($skipped !== null) {
            return $skipped;
        }
        if (!empty($GLOBALS['_FLOW_FORTNOX_GET_ONLY'])) {
            flow_fortnox_assert_get($method);
        }
        if (!empty($GLOBALS['_FLOW_FORTNOX_SCOPE_DENIED'])) {
            throw new LogicException('Fortnox-scope saknas. Inget nytt anrop och ingen ny inloggning.');
        }
        if ($body !== null) {
            $body = flow_fortnox_normalize_ids($body);
        }
        if (isset($GLOBALS['_FLOW_FORTNOX_REQUEST']) && is_callable($GLOBALS['_FLOW_FORTNOX_REQUEST'])) {
            try {
                $stub = ($GLOBALS['_FLOW_FORTNOX_REQUEST'])($method, $path, $body);
            } catch (FortnoxApiException $ex) {
                if (flow_fortnox_exception_is_missing_scope($ex)) {
                    flow_fortnox_scope_denied();
                } elseif (flow_fortnox_may_retry_read($ex->httpStatus, $ex->fortnoxCode, $ex->getMessage(), !empty($GLOBALS['_FLOW_FORTNOX_GET_ONLY']), $retried)) {
                    flow_fortnox_retry_pause();
                    return $this->request($method, $path, $body, true);
                }
                throw $ex;
            }
            return is_array($stub) ? $stub : [];
        }
        $url = 'https://api.fortnox.se/3' . $path;
        $headers = [
            'Authorization: Bearer ' . $this->getAccessToken(),
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        // Appvägen (kundens egen Fortnox): sökvärden som personnummer får inte nå loggen. Själva anropet ($url) är omaskat.
        $logPath = $this->account === 'App'
            ? flow_fortnox_mask_log_text(preg_replace('/([?&][^=&]*=)[^&]*/', '$1****', $path) ?? $path)
            : $path;
        appLog('fortnox_request', [
            'account' => $this->account,
            'method' => $method,
            'path' => $logPath,
        ]);
        $transport = flow_integration_run('fortnox', 'api', 'https://api.fortnox.se/3' . $logPath, function () use ($url, $method, $headers, $payload) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            if ($payload !== null && $method !== 'GET') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
            // Anslutningen ligger kvar: anropet skriver eller en databasrad sparas efteråt.
            $raw = flow_isolation_curl_exec($ch, 'fortnox');
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            return ['raw' => $raw, 'code' => $code, 'error' => $err];
        }, ['raw' => false, 'code' => 0, 'error' => '']);
        $raw = $transport['raw'] ?? false;
        $code = (int) ($transport['code'] ?? 0);
        $err = (string) ($transport['error'] ?? '');
        if ($raw === false) {
            throw new Exception($err !== '' ? $err : 'Ingen kontakt med Fortnox');
        }
        $data = json_decode((string) $raw, true);
        if ($code >= 400) {
            $ex = flow_fortnox_http_error($code, is_array($data) ? $data : []);
            if (flow_fortnox_exception_is_missing_scope($ex)) {
                flow_fortnox_scope_denied();
            } elseif (flow_fortnox_may_retry_read($ex->httpStatus, $ex->fortnoxCode, $ex->getMessage(), !empty($GLOBALS['_FLOW_FORTNOX_GET_ONLY']), $retried)) {
                flow_fortnox_retry_pause();
                return $this->request($method, $path, $body, true);
            }
            throw $ex;
        }
        return is_array($data) ? $data : [];
    }

    /** Läsning. Anropas bara med GET; skrivskyddet ligger i flow_fortnox_assert_get. */
    public function get(string $path): array
    {
        flow_fortnox_assert_get('GET');
        return $this->request('GET', $path);
    }
}
