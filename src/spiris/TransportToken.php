<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Anrop mot Spiris-API:t. All HTTP går via flow_integration_run('spiris', 'api', …), efter appens anropstak
 * (flow_spiris_rate_take). Rutinanrop loggas inte (bara fel, och aldrig query/$filter). 401 ⇒ ett tvingat refresh och ett omförsök, därefter «Spiris behöver kopplas om» (raden märks avvisad).
 * 429/ErrorCode 4010 ⇒ alla kunder pausar Retry-After sekunder, ingen omkörning. Loggen får bara metod, sökväg utan query,
 * HTTP-status, ErrorCode och ErrorId; aldrig DeveloperErrorMessage, Errors[].Message, $filter-värden eller kropp.
 * Test: $GLOBALS['_FLOW_SPIRIS_API_HTTP'] = callable(method, url, headers, body): array{code,body,retry_after} (inget nätverk).
 *
 * Antagande (ej verifierat i sandbox): 403 betyder saknad behörighet (scope ea:sales) tills en ErrorCode för «abonnemanget saknar
 * Integration» är känd (FLOW_SPIRIS_ERRORCODE_MAP, orsak 'plan'). Se docs/spiris.md.
 */
trait SpirisTransportToken
{
    private ?string $accessToken = null;

    private function exchange(): callable
    {
        return static fn (string $refresh): array => flow_spiris_app_exchange_refresh($refresh);
    }

    private function reconnect(int $status = 401): SpirisApiException
    {
        return new SpirisApiException('Spiris behöver kopplas om', $status, 0, '', 'reconnect');
    }

    private function accessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        $t = flow_spiris_app_access_token(); // kastar bara LogicException (tyst läge)
        if ($t === null || $t === '') {
            throw flow_spiris_app_needs_reconnect() ? $this->reconnect(0) : new SpirisApiException('Spiris är inte tillgängligt', 0, 0, '', 'generic');
        }

        return $this->accessToken = $t;
    }

    /** Access via samma låsta refresh som alla anrop. Används av röktestet. */
    public function refreshAccessToken(): string
    {
        $this->accessToken = null;
        try {
            return $this->accessToken = flow_spiris_app_oauth_refresh($this->exchange());
        } catch (LogicException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $e->getMessage() === 'Spiris behöver kopplas om' ? $this->reconnect(0) : new SpirisApiException('Spiris svarar inte', 0, 0, '', 'generic');
        }
    }

    /** @return array{code:int,body:string,retry_after:int} */
    private function send(string $method, string $path, ?string $payload, string $access): array
    {
        if (!flow_spiris_rate_take()) {
            throw new SpirisApiException('Spiris-taket är nått', 429, 4010, '', 'rate'); // ingen HTTP
        }
        $url = FLOW_SPIRIS_APP_API_BASE . ltrim($path, '/');
        $headers = ['Authorization: Bearer ' . $access, 'Accept: application/json', 'Content-Type: application/json'];
        $stub = $GLOBALS['_FLOW_SPIRIS_API_HTTP'] ?? null;
        if (is_callable($stub)) {
            $r = $stub($method, $url, $headers, $payload);

            return ['code' => (int) ($r['code'] ?? 0), 'body' => (string) ($r['body'] ?? ''), 'retry_after' => (int) ($r['retry_after'] ?? 0)];
        }
        $t = flow_integration_run('spiris', 'api', FLOW_SPIRIS_APP_API_BASE . (string) strtok(ltrim($path, '/'), '?'), static function () use ($url, $method, $headers, $payload): array {
            $body = '';
            $retry = 0;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$retry): int {
                    if (stripos($line, 'retry-after:') === 0) {
                        $retry = (int) trim(substr($line, 12));
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 1048576) {
                        return 0; // svar högst 1 MB
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ]);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
            $ok = flow_isolation_curl_exec($ch, 'spiris');
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return ['code' => $ok === true ? $code : 0, 'body' => $body, 'retry_after' => $retry];
        }, ['code' => 0, 'body' => '', 'retry_after' => 0]);
        $t = is_array($t) ? $t : [];

        return ['code' => (int) ($t['code'] ?? 0), 'body' => (string) ($t['body'] ?? ''), 'retry_after' => (int) ($t['retry_after'] ?? 0)];
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body = null): array
    {
        if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
            flow_kontakt_side_effect_note('spiris');
            throw new LogicException('Spiris är avstängt under sammanslagning och import.');
        }
        $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $access = $this->accessToken();
        $r = $this->send($method, $path, $payload, $access);
        if ($r['code'] === 401) {
            // Högst ett tvingat refresh och ett omförsök; ingen tredje gång.
            try {
                $this->accessToken = $access = flow_spiris_app_force_refresh($access, $this->exchange());
            } catch (LogicException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->log($method, $path, 401, 0, '');
                throw $e->getMessage() === 'Spiris behöver kopplas om' ? $this->reconnect() : new SpirisApiException('Spiris svarar inte', 401, 0, '', 'generic');
            }
            $r = $this->send($method, $path, $payload, $access);
            if ($r['code'] === 401) {
                flow_spiris_app_mark_rejected($access);
                $this->log($method, $path, 401, 0, '');
                throw $this->reconnect();
            }
        }
        if ($r['code'] >= 200 && $r['code'] < 300) {
            $j = json_decode($r['body'], true);

            return is_array($j) ? $j : [];
        }
        [$code, $id] = flow_spiris_error_fields($r['body']);
        $reason = flow_spiris_http_reason($r['code'], $code);
        $this->log($method, $path, $r['code'], $code, $id);
        if ($reason === 'rate') {
            flow_spiris_rate_block($r['retry_after'] > 0 ? $r['retry_after'] : 60);
        }

        throw new SpirisApiException('Spiris svarade ' . $r['code'], $r['code'], $code, $id, $reason);
    }

    private function log(string $method, string $path, int $status, int $code, string $id): void
    {
        if (($GLOBALS['_FLOW_SPIRIS_QUIET'] ?? false) === true) {
            return; // bara rökprovet sätter flaggan
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('spiris', 'Spiris ' . $method . ' ' . strtok($path, '?') . ': http=' . $status . ' kod=' . $code . ' id=' . $id);
        }
    }

    /** Läsning (GET). Skrivningar går bara genom metoderna i KundGenerell. @return array<string, mixed> */
    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /**
     * Ett enda läsanrop med ett ännu osparat access-token (scope-koll i OAuth-callbacken, innan kopplingen sparas). Går genom samma
     * send(): anropstak, 10 s, TLS och integrationsloggen. Inget 401-omförsök, ingen loggning av svaret. Kastar SpirisApiException
     * (rate) när taket är nått, LogicException under sammanslagning/import, annars bara status och ErrorCode. 429/4010 sätter rate_block.
     *
     * @return array{code:int,error:int}
     */
    public function probeRead(string $path, string $access): array
    {
        if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
            flow_kontakt_side_effect_note('spiris');
            throw new LogicException('Spiris är avstängt under sammanslagning och import.');
        }
        $r = $this->send('GET', $path, null, $access);
        $error = flow_spiris_error_fields($r['body'])[0];
        if ($r['code'] !== 200 && flow_spiris_http_reason($r['code'], $error) === 'rate') {
            flow_spiris_rate_block($r['retry_after'] > 0 ? $r['retry_after'] : 60); // som request(): 429/4010 backar av alla
        }

        return ['code' => $r['code'], 'error' => $error];
    }

    /** OData-textvärde: enkelfnutt dubblas, kontrolltecken och mer än 255 tecken avvisas (kastar utan att visa värdet). */
    public static function odataStr(string $v): string
    {
        if ($v === '' || mb_strlen($v) > 255 || preg_match('/[\x00-\x1F\x7F]/', $v) === 1) {
            throw new FlowSpirisContactException('Kontaktens uppgifter innehåller ogiltiga tecken.');
        }

        return "'" . str_replace("'", "''", $v) . "'";
    }

    /** /customers?$filter=…&$page=…&$pagesize=… (literal $ i parameternamnen, värden urlkodade). */
    public static function listPath(string $base, ?string $filter, int $page = 1, int $pagesize = 10): string
    {
        $q = [];
        if ($filter !== null && $filter !== '') {
            $q[] = '$filter=' . rawurlencode($filter);
        }
        $q[] = '$page=' . max(1, $page);
        $q[] = '$pagesize=' . max(1, min(100, $pagesize));

        return $base . '?' . implode('&', $q);
    }
}
