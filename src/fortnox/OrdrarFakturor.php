<?php

/**
 * Lista och hämta ordrar och fakturor.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxOrdrarFakturor
{
    /**
     * Orderlista (läser bara). $query t.ex. ['fromdate' => 'Y-m-d', 'limit' => 200].
     *
     * @return list<array<string,mixed>>
     */
    public function listOrders(array $query = []): array
    {
        $limit = max(1, min(500, (int) ($query['limit'] ?? 100)));
        $params = ['limit' => $limit, 'sortby' => 'documentnumber', 'sortorder' => 'descending'];
        foreach (['fromdate', 'todate', 'customername', 'customernumber', 'lastmodified'] as $k) {
            if (isset($query[$k]) && trim((string) $query[$k]) !== '') {
                $params[$k] = trim((string) $query[$k]);
            }
        }
        $data = $this->request('GET', '/orders?' . http_build_query($params));
        $rows = $data['Orders'] ?? [];
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    public function getOrder(string $orderNumber): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        return $this->request('GET', '/orders/' . rawurlencode($orderNumber));
    }

    /** Sätter leveransdatum på en order, en faktura eller en offert. */
    public function putDeliveryDate(string $kind, string $number, string $ymd): array
    {
        $spec = flow_fortnox_delivery_date_write($kind, $number, $ymd);
        return $this->request($spec['method'], $spec['path'], $spec['body']);
    }

    /** @param list<array<string,mixed>> $rows */
    public function saveOrderRows(string $orderNumber, array $rows): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        $liveIds = null;
        try {
            $live = $this->getOrder($orderNumber);
            $body = is_array($live['Order'] ?? null) ? $live['Order'] : $live;
            $liveIds = [];
            foreach (is_array($body['OrderRows'] ?? null) ? $body['OrderRows'] : [] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $id = trim((string) ($r['RowId'] ?? ''));
                if ($id !== '' && $id !== '0') {
                    $liveIds[$id] = true;
                }
            }
        } catch (Throwable) {
            $liveIds = null;
        }
        return $this->request('PUT', '/orders/' . rawurlencode($orderNumber), [
            'Order' => ['OrderRows' => self::cleanOrderRows(array_values($rows), false, $liveIds)],
        ]);
    }

    public function getInvoice(string $invoiceNumber): array
    {
        $invoiceNumber = trim($invoiceNumber);
        if ($invoiceNumber === '') {
            throw new Exception('Fakturanummer saknas.');
        }
        return $this->request('GET', '/invoices/' . rawurlencode($invoiceNumber));
    }

    public function getOffer(string $offerNumber): array
    {
        $offerNumber = trim($offerNumber);
        if ($offerNumber === '') {
            throw new Exception('Offertnummer saknas.');
        }
        return $this->request('GET', '/offers/' . rawurlencode($offerNumber));
    }
}
