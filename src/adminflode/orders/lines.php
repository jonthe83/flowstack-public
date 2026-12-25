<?php

declare(strict_types=1);

require_once __DIR__ . '/../../shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Orderrader. Kredit är ett negativt belopp eller ett negativt antal.
 * Inget av dem får nollställas eller bytas mot 1. Rabatt är som tidigare:
 * negativt à-pris och antal som inte är negativt.
 */

function af_orders_format_qty(float $n): string
{
    if (abs($n - round($n)) < 0.001) {
        return (string) (int) round($n);
    }

    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

/**
 * Antaltext i orderdomänen. Tomt eller noll blir tomt. Negativt antal behålls
 * på orderraden. Fortnox-fakturarader går inte den här vägen: där ger
 * af_ordrar_fortnox_qty_text tom sträng för antal <= 0, och anroparen sätter 1.
 */
function af_orders_qty_text(mixed $value): string
{
    if (is_string($value)) {
        $value = str_replace(',', '.', trim($value));
    }
    if ($value === '' || $value === null || !is_numeric($value)) {
        return '';
    }
    $n = (float) $value;
    if ($n < 0) {
        return af_orders_format_qty($n);
    }
    if ($n <= 0) {
        return '';
    }

    return af_orders_format_qty($n);
}

/** Belopp med tecken. Kredit (negativt) lämnas. */
function af_orders_line_money(mixed $value): int
{
    if (!function_exists('af_purchase_amount')) {
        return is_numeric($value) ? (int) round((float) $value) : 0;
    }

    return (int) round(af_purchase_amount($value));
}

function af_orders_line_is_credit(array $line): bool
{
    $amount = af_orders_line_money($line['amount'] ?? $line['price'] ?? $line['Price'] ?? 0);
    $qty = af_orders_qty_text($line['qty'] ?? $line['DeliveredQuantity'] ?? $line['OrderedQuantity'] ?? '');
    if ($amount < 0) {
        return true;
    }

    return $qty !== '' && (float) $qty < 0;
}

/**
 * Rabatt som i utbetalningen: negativt à-pris, antal som inte är negativt.
 * Kreditrad (positivt pris, antal −1) är inte rabatt.
 */
function af_orders_line_is_discount(array $line): bool
{
    if (function_exists('af_ordrar_payout_line_is_discount')) {
        return af_ordrar_payout_line_is_discount($line);
    }
    $price = af_orders_line_money($line['Price'] ?? $line['price'] ?? $line['amount'] ?? 0);
    $qtyText = af_orders_qty_text($line['DeliveredQuantity'] ?? $line['qty'] ?? '1');
    $qty = $qtyText === '' ? 1.0 : (float) $qtyText;

    return $price < 0 && $qty >= 0;
}

/**
 * Antal i en ordersummering. Negativt antal räknas. Noll eller tomt blir 1.
 * Fortnox att-betala och husarbete använder inte den här funktionen: där blir
 * antal <= 0 till 1, som före orderlagret.
 */
function af_orders_qty_for_sum(mixed $raw): float
{
    if (is_string($raw)) {
        $raw = str_replace(',', '.', trim($raw));
    }
    $qty = is_numeric($raw) ? (float) $raw : 1.0;
    if ($qty < 0) {
        return $qty;
    }
    if ($qty <= 0) {
        return 1.0;
    }

    return $qty;
}

/**
 * Behåller kredit- och rabattrader. Tar inte bort negativt belopp eller antal.
 *
 * @param list<array<string, mixed>> $lines
 * @return list<array<string, mixed>>
 */
function af_orders_keep_credit_lines(array $lines): array
{
    $out = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        if (array_key_exists('amount', $line)) {
            $line['amount'] = af_orders_line_money($line['amount']);
        }
        if (array_key_exists('price', $line) && $line['price'] !== '') {
            $line['price'] = (string) af_orders_line_money($line['price']);
        }
        if (array_key_exists('Price', $line) && is_numeric($line['Price'])) {
            $line['Price'] = af_orders_line_money($line['Price']);
        }
        foreach (['qty', 'DeliveredQuantity', 'OrderedQuantity'] as $key) {
            if (!array_key_exists($key, $line) || $line[$key] === '' || $line[$key] === null) {
                continue;
            }
            $text = af_orders_qty_text($line[$key]);
            if ($text !== '') {
                $line[$key] = $text;
            }
        }
        $out[] = $line;
    }

    return $out;
}
