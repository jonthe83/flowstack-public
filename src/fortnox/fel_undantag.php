<?php

/**
 * Fortnox-undantaget och hjälpare för HTTP-fel.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

class FortnoxApiException extends Exception
{
    public function __construct(
        string $message,
        public int $httpStatus = 0,
        public int $fortnoxCode = 0
    ) {
        parent::__construct($message);
    }
}

function flow_fortnox_http_error(int $status, array $data): FortnoxApiException
{
    $info = isset($data['ErrorInformation']) && is_array($data['ErrorInformation']) ? $data['ErrorInformation'] : [];
    $message = trim((string) ($info['message'] ?? $info['Message'] ?? $data['error_description'] ?? $data['error'] ?? ''));
    $code = (int) ($info['code'] ?? $info['Code'] ?? 0);
    if ($message === '') {
        $message = 'Fortnox HTTP ' . $status;
    }
    return new FortnoxApiException($message, $status, $code);
}

/** 2000663 — kopplingen saknar scope. Ingen licensfråga (2001101) och inget nytt försök. */
function flow_fortnox_is_missing_scope(int $status, int $fortnoxCode, string $message): bool
{
    unset($status);
    if ($fortnoxCode === 2000663) {
        return true;
    }
    return (bool) preg_match('/har inte behörighet för scope|no access to the current scope|saknar scope|missing scope/i', $message);
}

function flow_fortnox_exception_is_missing_scope(Throwable $e): bool
{
    if (!$e instanceof FortnoxApiException) {
        return flow_fortnox_is_missing_scope(0, 0, $e->getMessage());
    }
    return flow_fortnox_is_missing_scope($e->httpStatus, $e->fortnoxCode, $e->getMessage());
}

/**
 * Bara ett extra försök, och bara på 429 under en pågående läsning.
 * Saknat scope försöks aldrig om.
 */
function flow_fortnox_may_retry_read(int $status, int $fortnoxCode, string $message, bool $getOnly, bool $alreadyRetried): bool
{
    if (!$getOnly || $alreadyRetried || $status !== 429) {
        return false;
    }
    return !flow_fortnox_is_missing_scope($status, $fortnoxCode, $message);
}

function flow_fortnox_assert_get(string $method): void
{
    if ($method !== 'GET') {
        throw new LogicException('Fortnox-anropet får bara använda GET.');
    }
    assert($method === 'GET');
}

function flow_fortnox_retry_pause(): void
{
    $wait = array_key_exists('_FLOW_FORTNOX_SLEEP_US', $GLOBALS) ? (int) $GLOBALS['_FLOW_FORTNOX_SLEEP_US'] : 5000000;
    $GLOBALS['_FLOW_FORTNOX_RETRY_LAST_WAIT'] = $wait;
    if ($wait > 0 && empty($GLOBALS['_FLOW_FORTNOX_SLEEP_MOCK'])) {
        usleep($wait);
    }
}

function flow_fortnox_scope_denied(): void
{
    $GLOBALS['_FLOW_FORTNOX_SCOPE_DENIED'] = true;
}
