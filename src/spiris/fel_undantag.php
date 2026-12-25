<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Spiris-undantag. SpirisApiException bär bara HTTP-status, ErrorCode, ErrorId och en orsaksnyckel; aldrig svarstexten
 * (DeveloperErrorMessage och Errors[].Message kan innehålla namn). FlowSpirisContactException är en text som får visas som den är.
 */
final class SpirisApiException extends Exception
{
    /** @param string $reason generic|reconnect|rate|access|plan|rejected */
    public function __construct(
        string $message,
        public int $httpStatus = 0,
        public int $errorCode = 0,
        public string $errorId = '',
        public string $reason = 'generic'
    ) {
        parent::__construct($message);
    }
}

final class FlowSpirisContactException extends InvalidArgumentException
{
}

/**
 * ErrorCode ⇒ orsak. Bara verifierade koder: 4010 = anropstaket (rate-limits, dokumenterat). 4005 sågs bara på 401 utan token
 * (hanteras via HTTP-status). Koden för «abonnemanget saknar Integration» är inte känd; fyll 'plan' här när sandbox visat den.
 */
const FLOW_SPIRIS_ERRORCODE_MAP = [4010 => 'rate'];

/**
 * @param array<int, string> $map
 * @return string generic|rate|access|plan|rejected (reconnect sätts bara av 401-hanteringen)
 */
function flow_spiris_http_reason(int $status, int $errorCode, array $map = FLOW_SPIRIS_ERRORCODE_MAP): string
{
    if (isset($map[$errorCode])) {
        return $map[$errorCode];
    }
    if ($status === 429) {
        return 'rate';
    }
    if ($status === 403) {
        return 'access';
    }

    return $status === 400 || $status === 422 ? 'rejected' : 'generic';
}

/** @return array{0:int,1:string} ErrorCode och ErrorId ur ett felsvar; aldrig något annat ur kroppen. */
function flow_spiris_error_fields(string $raw): array
{
    $j = json_decode($raw, true);
    if (is_array($j) && isset($j[0]) && is_array($j[0])) {
        $j = $j[0]; // valideringsfel kommer som lista av CommonError
    }
    if (!is_array($j)) {
        return [0, ''];
    }
    $code = isset($j['ErrorCode']) && (is_int($j['ErrorCode']) || (is_string($j['ErrorCode']) && ctype_digit($j['ErrorCode']))) ? (int) $j['ErrorCode'] : 0;
    $id = is_string($j['ErrorId'] ?? null) && preg_match('/\A[0-9a-f-]{36}\z/i', $j['ErrorId']) === 1 ? $j['ErrorId'] : '';

    return [$code, $id];
}

/** GUID. Inget från ett svar visas eller sparas utan denna kontroll. */
function flow_spiris_id_ok(string $id): bool
{
    return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id) === 1;
}

function flow_spiris_number_ok(string $number): bool
{
    return preg_match('/\A[0-9A-Za-z._-]{1,32}\z/', $number) === 1;
}
