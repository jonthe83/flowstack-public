<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fortnox_kund_fakturasummor.php';

/**
 * fortnox.invoices_read: bara GET mot /invoices och /customers/{nr}.
 * Samma klient som fortnox.kund_fakturasummor. Inkorgstoken eller AgentApis scope. Ingen skrivning.
 * dry ändrar inget, anropet läser ändå.
 * shortcut: en gemensam 15s-gräns för fakturasidor och kundkort, Fortnox ligger kring 25 anrop per 5s.
 */

function flow_fortnox_invoices_read_authorized(): bool
{
    if (function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }
    if (!function_exists('flow_hook_scoped_authorized')) {
        require_once __DIR__ . '/hook_scoped_tokens.php';
    }

    return flow_hook_scoped_authorized('fortnox.invoices_read');
}

function flow_fortnox_invoices_read(array $input): array
{
    if (!flow_fortnox_invoices_read_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    if (array_key_exists('cursor', $input) && $input['cursor'] !== null && $input['cursor'] !== '') {
        if (!is_string($input['cursor']) || flow_fortnox_invoices_read_cursor_shape($input['cursor']) === null) {
            return ['ok' => false, 'error' => 'Ogiltig cursor.', 'status' => 400];
        }
    }
    $company = flow_fortnox_invoices_read_company($input);
    if ($company === null) {
        return ['ok' => false, 'error' => 'Ogiltigt bolag.', 'status' => 400];
    }
    $account = flow_fortnox_token_account_key($company);
    if ($account !== 'Hq' && $account !== 'Branch') {
        return ['ok' => false, 'error' => 'Ogiltigt bolag.', 'status' => 400];
    }
    $from = flow_fortnox_invoices_read_date($input, 'fromdate', '2025-01-01');
    $to = flow_fortnox_invoices_read_date($input, 'todate', '2026-12-31');
    if ($from === null || $to === null || $from > $to) {
        return ['ok' => false, 'error' => 'Ogiltigt datum.', 'status' => 400];
    }
    $window = flow_fortnox_invoices_read_window($input, $company, $from, $to);
    if (isset($window['error'])) {
        return ['ok' => false, 'error' => (string) $window['error'], 'status' => 400];
    }
    $hadGet = array_key_exists('_FLOW_FORTNOX_GET_ONLY', $GLOBALS);
    $prevGet = $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] ?? null;
    $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = true;
    try {
        $api = flow_fortnox_kund_fakturasummor_client($account);
        if (!is_object($api) || !method_exists($api, 'listPage') || !method_exists($api, 'get')) {
            return ['ok' => false, 'error' => 'Fakturorna gick inte att hämta.', 'status' => 400];
        }
        $loaded = flow_fortnox_invoices_read_load($api, $from, $to, $window);
    } catch (FortnoxApiException $e) {
        return flow_fortnox_invoices_read_api_error($e);
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Fakturorna gick inte att hämta.', 'status' => 400];
    } finally {
        if ($hadGet) {
            $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = $prevGet;
        } else {
            unset($GLOBALS['_FLOW_FORTNOX_GET_ONLY']);
        }
    }
    $out = [
        'ok' => true,
        'company' => $company,
        'fromdate' => $from,
        'todate' => $to,
        'invoices' => $loaded['invoices'],
        'customers' => $loaded['customers'],
        'counts' => [
            'invoices' => count($loaded['invoices']),
            'customers' => count($loaded['customers']),
        ],
    ];
    if ($loaded['next'] !== null) {
        if (!empty($window['resume']) && $loaded['next']['page'] === $window['page'] && $loaded['next']['offset'] === $window['offset']) {
            return ['ok' => false, 'error' => 'Tidsgränsen nåddes innan nästa kund.', 'status' => 400];
        }
        $cursor = flow_fortnox_invoices_read_cursor_make($company, $from, $to, $loaded['next'], $window);
        if ($cursor === '') {
            return ['ok' => false, 'error' => 'Ogiltig cursor.', 'status' => 400];
        }
        $out['next_cursor'] = $cursor;
    }

    return $out;
}

/**
 * @return array{page:int,limit:int,single:bool,offset:int,resume:bool}|array{error:string}
 */
function flow_fortnox_invoices_read_window(array $input, string $company, string $from, string $to): array
{
    if (array_key_exists('cursor', $input) && $input['cursor'] !== null && $input['cursor'] !== '') {
        $cursor = flow_fortnox_invoices_read_cursor_shape(is_string($input['cursor']) ? $input['cursor'] : '');
        if ($cursor === null) {
            return ['error' => 'Ogiltig cursor.'];
        }
        if ($cursor['c'] !== $company || $cursor['f'] !== $from || $cursor['t'] !== $to) {
            return ['error' => 'Ogiltig cursor.'];
        }

        return [
            'page' => $cursor['p'],
            'limit' => $cursor['l'],
            'single' => $cursor['s'] === 1,
            'offset' => $cursor['o'],
            'resume' => true,
        ];
    }
    $page = 1;
    $limit = 100;
    $single = false;
    if (array_key_exists('page', $input) && $input['page'] !== null && $input['page'] !== '') {
        $parsed = flow_fortnox_invoices_read_int($input['page'], 10000);
        if ($parsed === null) {
            return ['error' => 'Ogiltig sida.'];
        }
        $page = $parsed;
        $single = true;
    }
    if (array_key_exists('limit', $input) && $input['limit'] !== null && $input['limit'] !== '') {
        $parsed = flow_fortnox_invoices_read_int($input['limit'], 100);
        if ($parsed === null) {
            return ['error' => 'Ogiltig limit.'];
        }
        $limit = $parsed;
        $single = true;
    }

    return ['page' => $page, 'limit' => $limit, 'single' => $single, 'offset' => 0, 'resume' => false];
}

/**
 * @param array{page:int,limit:int,single:bool,offset:int,resume:bool} $window
 * @return array{invoices:list<array<string,mixed>>,customers:list<array<string,string>>,next:?array{page:int,offset:int}}
 */
function flow_fortnox_invoices_read_load(object $api, string $from, string $to, array $window): array
{
    $page = $window['page'];
    $limit = $window['limit'];
    $single = $window['single'];
    $offset = $window['offset'];
    $deadline = flow_fortnox_invoices_read_now() + flow_fortnox_invoices_read_budget();
    $worked = false;
    $paced = false;
    $invoices = [];
    $customers = [];
    $done = [];
    $open = static function () use (&$worked, $deadline): bool {
        if (!$worked) {
            return true;
        }

        return flow_fortnox_invoices_read_now() < $deadline;
    };
    $pace = static function () use (&$paced): void {
        if ($paced) {
            flow_fortnox_invoices_read_pause();
        }
        $paced = true;
    };
    $query = ['fromdate' => $from, 'todate' => $to];
    $pages = 1;
    do {
        if (!$open()) {
            return flow_fortnox_invoices_read_done($invoices, $customers, $page, $offset);
        }
        $pace();
        $worked = true;
        $chunk = $api->listPage('/invoices', 'Invoices', $query, $page, $limit);
        if (!is_array($chunk)) {
            throw new RuntimeException('Fakturalistan saknas.');
        }
        $numbers = [];
        foreach ((array) ($chunk['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $invoice = flow_fortnox_invoices_read_invoice_row($row);
            if ($invoice === null) {
                continue;
            }
            if ($offset === 0) {
                $invoices[] = $invoice;
            }
            $number = $invoice['CustomerNumber'];
            if ($number === '' || !flow_fortnox_invoices_read_customer_number_ok($number) || isset($numbers[$number])) {
                continue;
            }
            $numbers[$number] = $number;
        }
        $numbers = array_values($numbers);
        usort($numbers, 'strnatcmp');
        $pages = (int) ($chunk['pages'] ?? 1);
        if ($pages < 1) {
            $pages = 1;
        }
        $index = min($offset, count($numbers));
        // Bara sidan cursorn pekar på: ett kundkort även om fakturasidan tog hela tidsgränsen.
        $slot = !empty($window['resume']) && $page === $window['page'];
        foreach (array_slice($numbers, $index) as $number) {
            if (isset($done[$number])) {
                $index++;
                continue;
            }
            if (!$slot && !$open()) {
                return flow_fortnox_invoices_read_done($invoices, $customers, $page, $index);
            }
            $slot = false;
            $done[$number] = true;
            $pace();
            $worked = true;
            $index++;
            try {
                $data = $api->get('/customers/' . rawurlencode($number));
            } catch (FortnoxApiException $e) {
                if ($e->httpStatus === 404) {
                    continue;
                }
                throw $e;
            }
            $body = is_array($data['Customer'] ?? null) ? $data['Customer'] : (is_array($data) ? $data : []);
            $customers[] = flow_fortnox_invoices_read_customer_row($body, $number);
        }
        $page++;
        $offset = 0;
        $nextPage = $page <= $pages ? $page : null;
        if ($single || !$open() || $nextPage === null) {
            return flow_fortnox_invoices_read_done($invoices, $customers, $nextPage, 0);
        }
    } while ($page <= 1000);

    return flow_fortnox_invoices_read_done($invoices, $customers, $page <= $pages ? $page : null, 0);
}

/**
 * @param list<array<string,mixed>> $invoices
 * @param list<array<string,string>> $customers
 * @return array{invoices:list<array<string,mixed>>,customers:list<array<string,string>>,next:?array{page:int,offset:int}}
 */
function flow_fortnox_invoices_read_done(array $invoices, array $customers, ?int $nextPage, int $offset): array
{
    usort($customers, static fn (array $a, array $b): int => strcmp($a['CustomerNumber'], $b['CustomerNumber']));

    return [
        'invoices' => $invoices,
        'customers' => $customers,
        'next' => $nextPage === null ? null : ['page' => $nextPage, 'offset' => $offset],
    ];
}

function flow_fortnox_invoices_read_company(array $input): ?string
{
    $raw = $input['company'] ?? '';
    if (!is_string($raw)) {
        return null;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower(trim($raw), 'UTF-8') : strtolower(trim($raw));

    return $fold === 'flow' || $fold === 'branch' ? $fold : null;
}

function flow_fortnox_invoices_read_date(array $input, string $key, string $default): ?string
{
    if (!array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
        return $default;
    }
    $parsed = flow_fortnox_kund_fakturasummor_date([$key => $input[$key]], $key);
    if ($parsed === null || $parsed === '') {
        return null;
    }

    return $parsed;
}

function flow_fortnox_invoices_read_int(mixed $raw, int $max): ?int
{
    if (is_string($raw)) {
        $raw = trim($raw);
        if (preg_match('/\A[1-9][0-9]*\z/', $raw) !== 1) {
            return null;
        }
        $raw = (int) $raw;
    }
    if (!is_int($raw) || $raw < 1 || $raw > $max) {
        return null;
    }

    return $raw;
}

function flow_fortnox_invoices_read_b64(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function flow_fortnox_invoices_read_b64_decode(string $raw): ?string
{
    if ($raw === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $raw) !== 1) {
        return null;
    }
    $b64 = strtr($raw, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad !== 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $text = base64_decode($b64, true);

    return is_string($text) && base64_encode($text) === $b64 ? $text : null;
}

/**
 * @return array{c:string,f:string,t:string,p:int,o:int,l:int,s:int}|null
 */
function flow_fortnox_invoices_read_cursor_shape(string $raw): ?array
{
    if ($raw === '' || strlen($raw) > 400) {
        return null;
    }
    $json = flow_fortnox_invoices_read_b64_decode($raw);
    if ($json === null || $json === '' || !str_starts_with($json, '{')) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return null;
    }
    $keys = array_keys($data);
    sort($keys);
    if ($keys !== ['c', 'f', 'l', 'o', 'p', 's', 't']) {
        return null;
    }
    if (($data['c'] !== 'flow' && $data['c'] !== 'branch') || !is_string($data['f']) || !is_string($data['t'])) {
        return null;
    }
    if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $data['f']) !== 1 || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $data['t']) !== 1) {
        return null;
    }
    foreach (['p' => 10000, 'l' => 100] as $key => $max) {
        if (!is_int($data[$key]) || $data[$key] < 1 || $data[$key] > $max) {
            return null;
        }
    }
    if (!is_int($data['o']) || $data['o'] < 0 || $data['o'] > 100 || ($data['s'] !== 0 && $data['s'] !== 1)) {
        return null;
    }

    return $data;
}

/**
 * @param array{page:int,offset:int} $next
 * @param array{page:int,limit:int,single:bool,offset:int,resume:bool} $window
 */
function flow_fortnox_invoices_read_cursor_make(string $company, string $from, string $to, array $next, array $window): string
{
    $payload = json_encode([
        'c' => $company,
        'f' => $from,
        't' => $to,
        'p' => $next['page'],
        'o' => $next['offset'],
        'l' => $window['limit'],
        's' => $window['single'] ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($payload)) {
        return '';
    }

    return flow_fortnox_invoices_read_b64($payload);
}

function flow_fortnox_invoices_read_now(): float
{
    $clock = $GLOBALS['_FLOW_FORTNOX_INVOICES_READ_CLOCK'] ?? null;
    if (is_callable($clock)) {
        return (float) $clock();
    }

    return microtime(true);
}

function flow_fortnox_invoices_read_budget(): float
{
    if (!array_key_exists('_FLOW_FORTNOX_INVOICES_READ_BUDGET_S', $GLOBALS)) {
        // 10 s: budget + 429-retrypaus (5 s) + omanrop ska bli klart under hookens röda gräns på 20 s.
        return 10.0;
    }
    $budget = (float) $GLOBALS['_FLOW_FORTNOX_INVOICES_READ_BUDGET_S'];

    return $budget < 0 ? 0.0 : $budget;
}

function flow_fortnox_invoices_read_pause(): void
{
    $GLOBALS['_FLOW_FORTNOX_INVOICES_READ_PAUSES'] = (int) ($GLOBALS['_FLOW_FORTNOX_INVOICES_READ_PAUSES'] ?? 0) + 1;
    $wait = array_key_exists('_FLOW_FORTNOX_INVOICES_READ_SLEEP_US', $GLOBALS)
        ? (int) $GLOBALS['_FLOW_FORTNOX_INVOICES_READ_SLEEP_US']
        : 250000;
    if ($wait > 0) {
        usleep($wait);
    }
}

function flow_fortnox_invoices_read_api_error(FortnoxApiException $e): array
{
    if ($e->httpStatus === 401) {
        return ['ok' => false, 'error' => 'Fortnox nekade läsningen.', 'status' => 401];
    }
    if ($e->httpStatus === 429) {
        return ['ok' => false, 'error' => 'Fortnox begränsade anropen.', 'status' => 429];
    }

    return ['ok' => false, 'error' => 'Fakturorna gick inte att hämta.', 'status' => 400];
}

/** @return array<string,mixed>|null */
function flow_fortnox_invoices_read_invoice_row(array $invoice): ?array
{
    $doc = flow_fortnox_kund_fakturasummor_text($invoice, 'DocumentNumber');
    if ($doc === '') {
        return null;
    }
    $ex = array_key_exists('TotalExcludingVAT', $invoice)
        ? flow_fortnox_invoices_read_money($invoice, 'TotalExcludingVAT')
        : flow_fortnox_invoices_read_money($invoice, 'Net');

    return [
        'DocumentNumber' => $doc,
        'InvoiceDate' => flow_fortnox_kund_fakturasummor_ymd($invoice['InvoiceDate'] ?? ''),
        'Total' => flow_fortnox_invoices_read_money($invoice, 'Total'),
        'TotalExcludingVAT' => $ex,
        'CustomerNumber' => flow_fortnox_kund_fakturasummor_text($invoice, 'CustomerNumber'),
        'CustomerName' => flow_fortnox_kund_fakturasummor_public(flow_fortnox_kund_fakturasummor_text($invoice, 'CustomerName')),
        'Cancelled' => flow_fortnox_kund_fakturasummor_flag($invoice['Cancelled'] ?? false),
        'Credit' => flow_fortnox_kund_fakturasummor_credit($invoice),
    ];
}

/** @return array{CustomerNumber:string,Name:string,Email:string,Phone1:string,Phone2:string,City:string} */
function flow_fortnox_invoices_read_customer_row(array $row, string $number): array
{
    $text = static function (string $key) use ($row): string {
        return flow_fortnox_kund_fakturasummor_public(flow_fortnox_kund_fakturasummor_text($row, $key));
    };
    $got = flow_fortnox_kund_fakturasummor_text($row, 'CustomerNumber');

    return [
        'CustomerNumber' => $got !== '' ? $got : $number,
        'Name' => $text('Name'),
        'Email' => $text('Email'),
        'Phone1' => $text('Phone1'),
        'Phone2' => $text('Phone2'),
        'City' => $text('City'),
    ];
}

function flow_fortnox_invoices_read_money(array $row, string $key): ?float
{
    if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
        return null;
    }
    $raw = $row[$key];
    if (is_string($raw)) {
        $raw = trim($raw);
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
    } elseif (!is_int($raw) && !is_float($raw)) {
        return null;
    }
    $amount = (float) $raw;
    if (!is_finite($amount)) {
        return null;
    }

    return round($amount, 2);
}

function flow_fortnox_invoices_read_customer_number_ok(string $number): bool
{
    return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,30}\z/', $number) === 1;
}
