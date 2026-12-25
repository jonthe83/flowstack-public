<?php

/**
 * Leveransdatum och artikelhjälpare.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * DeliveryDate skrivs som YYYY-MM-DD.
 * Faktura: PUT /3/invoices/{n} {"Invoice":{"DeliveryDate":"YYYY-MM-DD"}}
 * Order:   PUT /3/orders/{n}   {"Order":{"DeliveryDate":"YYYY-MM-DD"}}
 * Offert:  PUT /3/offers/{n}   {"Offer":{"DeliveryDate":"YYYY-MM-DD"}}
 * path är det request() skickar (värden utan /3). wire är sökvägen mot api.fortnox.se.
 *
 * @return array{method:string,path:string,wire:string,body:array<string,array{DeliveryDate:string}>}
 */
function flow_fortnox_delivery_date_write(string $kind, string $number, string $ymd): array
{
    $number = trim($number);
    $ymd = flow_fortnox_delivery_ymd($ymd);
    $kind = strtolower(trim($kind));
    $segment = match ($kind) {
        'invoice', 'faktura' => 'invoices',
        'order' => 'orders',
        'offer', 'offert' => 'offers',
        default => '',
    };
    $wrap = match ($segment) {
        'invoices' => 'Invoice',
        'orders' => 'Order',
        'offers' => 'Offer',
        default => '',
    };
    if ($segment === '' || $wrap === '' || $number === '' || $ymd === '' || str_contains($number, '/') || str_contains($number, '\\')) {
        throw new InvalidArgumentException('Leveransdatum saknas.');
    }
    $path = '/' . $segment . '/' . rawurlencode($number);
    return [
        'method' => 'PUT',
        'path' => $path,
        'wire' => '/3' . $path,
        'body' => [$wrap => ['DeliveryDate' => $ymd]],
    ];
}

/** Datumdelen av en bokningstid. Tom sträng om det inte är ett riktigt datum. */
function flow_fortnox_delivery_ymd(string $raw): string
{
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($raw), $match) !== 1) {
        return '';
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $match[1]);
    if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d') !== $match[1]) {
        return '';
    }
    return $match[1];
}

function flow_fortnox_article_lookup_reason(int $status, int $code, string $message): string
{
    if ($status === 401 || $status === 403 || flow_fortnox_is_missing_scope($status, $code, $message)) {
        return 'auth';
    }
    if ($status === 404) {
        return 'not_found';
    }
    return 'other';
}

function flow_fortnox_article_safe_detail(string $message): string
{
    $message = flow_fortnox_mask_log_text($message);
    $message = preg_replace('/(bearer|access_token|refresh_token|client_secret)\s*[:=]?\s*\S+/i', '$1 ****', $message) ?? $message;
    if (strlen($message) > 180) {
        $message = substr($message, 0, 180);
    }
    return $message;
}

/** Kort paus mellan artikel-GET så en förhandsvisning inte träffar Fortnox 429. */
function flow_fortnox_article_pause(): void
{
    $GLOBALS['_FLOW_FORTNOX_ARTICLE_PAUSES'] = (int) ($GLOBALS['_FLOW_FORTNOX_ARTICLE_PAUSES'] ?? 0) + 1;
    $pause = (int) ($GLOBALS['_FLOW_FORTNOX_ARTICLE_PAUSE_US'] ?? 200000);
    if ($pause > 0) {
        usleep($pause);
    }
}
