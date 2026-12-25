<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Gemensamma hjälpare för resursmodulerna under src/api/resurser/ (Fas 1B): paginering, validering och svarsform.
 * Tenant kommer alltid ur nyckeln ($ctx['tenant_id'], bunden av flow_api_authenticate), aldrig ur parametrar eller kropp.
 */

const FLOW_API_LIMIT_DEFAULT = 25;
const FLOW_API_LIMIT_MAX = 100;

/**
 * Laddar kärnmoduler under src/ som en resurs behöver. Webben (/api/v1, /api/mcp) har ingen inloggningskaka och laddar därför bara
 * flow_bootstrap_core_files(); CLI och tester laddar hela legacy-listan, vilket döljer saknade moduler. Varje resursmodul har en egen
 * boot-funktion som anropar den här efter autentisering och tenantbindning. Filerna har bara deklarationer (require_once), ingen kundkod.
 *
 * @param list<string> $files filnamn relativt src/ (samma form som flow_bootstrap_legacy_files())
 */
function flow_api_load_core(array $files): void
{
    if (function_exists('flow_bootstrap_load_files')) {
        flow_bootstrap_load_files($files);

        return;
    }
    foreach ($files as $file) {
        if (!str_starts_with($file, 'kunder:')) {
            require_once dirname(__DIR__) . '/' . $file;
        }
    }
}

/** @param list<array{field: string, message: string}> $fields */
function flow_api_invalid(array $fields, string $message = 'Ogiltiga fält.'): FlowApiException
{
    return new FlowApiException(400, 'validation_error', $message, $fields);
}

function flow_api_not_found(string $what = 'Resursen'): FlowApiException
{
    return new FlowApiException(404, 'not_found', $what . ' finns inte.');
}

/**
 * ?limit (1–100, förval 25) samt ?cursor (ogenomskinlig) eller ?offset. Ogiltigt värde ger 400 med fältlista.
 *
 * @param array<string, mixed> $query
 * @return array{limit: int, offset: int}
 */
function flow_api_page_params(array $query): array
{
    $bad = [];
    $limit = FLOW_API_LIMIT_DEFAULT;
    if (isset($query['limit']) && $query['limit'] !== '') {
        $raw = $query['limit'];
        if (!is_scalar($raw) || preg_match('/\A\d{1,6}\z/', (string) $raw) !== 1 || (int) $raw < 1 || (int) $raw > FLOW_API_LIMIT_MAX) {
            $bad[] = ['field' => 'limit', 'message' => 'Heltal mellan 1 och ' . FLOW_API_LIMIT_MAX . '.'];
        } else {
            $limit = (int) $raw;
        }
    }
    $offset = 0;
    if (isset($query['cursor']) && $query['cursor'] !== '') {
        $dec = is_string($query['cursor']) ? base64_decode(strtr($query['cursor'], '-_', '+/'), true) : false;
        if ($dec === false || preg_match('/\Ao:(\d{1,9})\z/', $dec, $m) !== 1) {
            $bad[] = ['field' => 'cursor', 'message' => 'Ogiltig cursor.'];
        } else {
            $offset = (int) $m[1];
        }
    } elseif (isset($query['offset']) && $query['offset'] !== '') {
        $raw = $query['offset'];
        if (!is_scalar($raw) || preg_match('/\A\d{1,9}\z/', (string) $raw) !== 1) {
            $bad[] = ['field' => 'offset', 'message' => 'Heltal 0 eller större.'];
        } else {
            $offset = (int) $raw;
        }
    }
    if ($bad !== []) {
        throw flow_api_invalid($bad);
    }

    return ['limit' => $limit, 'offset' => $offset];
}

/** Ogenomskinlig cursor för nästa sida. */
function flow_api_cursor(int $offset): string
{
    return rtrim(strtr(base64_encode('o:' . $offset), '+/', '-_'), '=');
}

/**
 * Listsvar: {data: [...], meta: {limit, offset, count, total, next_cursor}}. $rows är redan klippt till sidan
 * (hämta limit+1 rader för att veta om det finns fler, skicka $hasMore).
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_api_list_response(array $rows, array $page, ?int $total, bool $hasMore): array
{
    $meta = [
        'limit' => $page['limit'],
        'offset' => $page['offset'],
        'count' => count($rows),
        'total' => $total,
        'next_cursor' => $hasMore ? flow_api_cursor($page['offset'] + $page['limit']) : null,
    ];

    return flow_api_ok($rows, $meta);
}

/** Sträng-parameter ur query: trimmad, tom sträng om saknas. Icke-skalärt ger 400. @param array<string, mixed> $query */
function flow_api_query_str(array $query, string $name, int $max = 200): string
{
    if (!isset($query[$name])) {
        return '';
    }
    if (!is_string($query[$name])) {
        throw flow_api_invalid([['field' => $name, 'message' => 'Måste vara text.']]);
    }
    $v = trim($query[$name]);
    if (mb_strlen($v) > $max) {
        throw flow_api_invalid([['field' => $name, 'message' => 'Högst ' . $max . ' tecken.']]);
    }

    return $v;
}

/** Datum «Y-m-d» eller «Y-m-d H:i[:s]»/ISO 8601 → «Y-m-d H:i:s» (lokal tid). Null vid ogiltigt. */
function flow_api_parse_datetime(string $v): ?string
{
    $v = trim($v);
    $tz = new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);
    if ($d instanceof DateTimeImmutable && $d->format('Y-m-d') === $v) {
        return $d->format('Y-m-d H:i:s');
    }
    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d\TH:i:s', '!Y-m-d\TH:i', '!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s.uP'] as $fmt) {
        $d = DateTimeImmutable::createFromFormat($fmt, $v, $tz);
        $errors = DateTimeImmutable::getLastErrors(); // false (PHP >= 8.2) eller räknare utan fel (äldre)
        if ($d instanceof DateTimeImmutable && ($errors === false || ($errors['error_count'] === 0 && $errors['warning_count'] === 0))) {
            return $d->setTimezone($tz)->format('Y-m-d H:i:s');
        }
    }

    return null;
}

/** Kroppen måste vara ett JSON-objekt (inte lista). @param array<string, mixed> $req @return array<string, mixed> */
function flow_api_body(array $req): array
{
    $b = $req['body'] ?? [];
    if (!is_array($b) || ($b !== [] && array_is_list($b))) {
        throw flow_api_invalid([['field' => 'body', 'message' => 'Kroppen måste vara ett JSON-objekt.']]);
    }

    return $b;
}

/**
 * Kontrollerar att kroppen bara har tillåtna nycklar. Okända fält ger 400 (särskilt tenant_id och liknande).
 *
 * @param array<string, mixed> $body
 * @param list<string> $allowed
 */
function flow_api_reject_unknown(array $body, array $allowed): void
{
    $bad = flow_api_unknown_fields($body, $allowed);
    if ($bad !== []) {
        throw flow_api_invalid($bad);
    }
}

/**
 * Fältlista för nycklar som inte är tillåtna.
 *
 * @param array<string, mixed> $body
 * @param list<string> $allowed
 * @return list<array{field: string, message: string}>
 */
function flow_api_unknown_fields(array $body, array $allowed, string $prefix = ''): array
{
    $bad = [];
    foreach (array_keys($body) as $k) {
        if (!in_array((string) $k, $allowed, true)) {
            $bad[] = ['field' => $prefix . (string) $k, 'message' => 'Okänt eller skrivskyddat fält.'];
        }
    }

    return $bad;
}

/** Sträng-fält ur kropp: null om saknas, 400-fel läggs i $errors vid fel typ eller för långt. @param array<string, mixed> $body @param list<array{field: string, message: string}> $errors */
function flow_api_body_str(array $body, string $field, int $max, array &$errors, bool $allowEmpty = true): ?string
{
    if (!array_key_exists($field, $body)) {
        return null;
    }
    $v = $body[$field];
    if ($v === null) {
        $v = '';
    }
    if (!is_string($v)) {
        $errors[] = ['field' => $field, 'message' => 'Måste vara text.'];

        return null;
    }
    $v = trim($v);
    if (!$allowEmpty && $v === '') {
        $errors[] = ['field' => $field, 'message' => 'Får inte vara tomt.'];

        return null;
    }
    if (mb_strlen($v) > $max) {
        $errors[] = ['field' => $field, 'message' => 'Högst ' . $max . ' tecken.'];

        return null;
    }

    return $v;
}

/** Resurs-id ur sökvägen: bara [A-Za-z0-9_-], högst 64 tecken (routern ger redan det). */
function flow_api_id_param(array $params): string
{
    return substr((string) ($params['id'] ?? ''), 0, 64);
}
