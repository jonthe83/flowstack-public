<?php

/**
 * Kundlista per bolag: totalt fakturerat i perioden.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Kundlista per bolag: totalt fakturerat inkl moms i perioden (kredit dras av, makulerade räknas inte). Read-only. */
function flow_fortnox_customer_totals(string $account, string $from, string $to, int $sleepUs = 250000): array
{
    $api = new FortnoxAPI($account);
    $customers = $api->listAll('/customers', 'Customers', [], $sleepUs);
    usleep($sleepUs);
    $invoices = $api->listAll('/invoices', 'Invoices', ['fromdate' => $from, 'todate' => $to], $sleepUs);
    $rows = [];
    foreach ($customers as $c) {
        $nr = (string) ($c['CustomerNumber'] ?? '');
        if ($nr === '') {
            continue;
        }
        $rows[$nr] = ['kundnr' => $nr, 'namn' => (string) ($c['Name'] ?? ''), 'ort' => (string) ($c['City'] ?? ''),
            'epost' => (string) ($c['Email'] ?? ''), 'total' => 0.0, 'fakturor' => 0];
    }
    $cancelled = 0;
    foreach ($invoices as $inv) {
        $date = (string) ($inv['InvoiceDate'] ?? '');
        if ($date !== '' && ($date < $from || $date > $to)) {
            continue;
        }
        $c = $inv['Cancelled'] ?? false;
        if ($c === true || $c === 'true' || $c === 1) {
            $cancelled++;
            continue;
        }
        $amount = (float) ($inv['Total'] ?? 0);
        $rate = (float) ($inv['CurrencyRate'] ?? 1);
        if (strtoupper((string) ($inv['Currency'] ?? 'SEK')) !== 'SEK' && $rate > 0) {
            $amount *= $rate;
        }
        $cr = $inv['Credit'] ?? false;
        if ($cr === true || $cr === 'true' || $cr === 1) {
            $amount = -abs($amount);
        }
        $nr = (string) ($inv['CustomerNumber'] ?? '');
        if (!isset($rows[$nr])) {
            $rows[$nr] = ['kundnr' => $nr, 'namn' => (string) ($inv['CustomerName'] ?? ''), 'ort' => (string) ($inv['City'] ?? ''), 'epost' => '', 'total' => 0.0, 'fakturor' => 0];
        }
        $rows[$nr]['total'] += $amount;
        $rows[$nr]['fakturor']++;
    }
    $list = array_values($rows);
    foreach ($list as &$r) {
        $r['total'] = round($r['total'], 2);
    }
    unset($r);
    usort($list, fn ($a, $b) => $b['total'] <=> $a['total']);
    return ['account' => $account, 'from' => $from, 'to' => $to, 'kunder' => count($customers), 'fakturor' => count($invoices), 'makulerade' => $cancelled, 'rows' => $list];
}
