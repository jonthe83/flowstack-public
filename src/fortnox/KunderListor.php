<?php

/**
 * Kunder och listning.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxKunderListor
{
    /** Läser ett kundkort. Organisationsnumret lämnas kvar i svaret och loggas inte. */
    public function getCustomer(string $number): array
    {
        $number = trim($number);
        if ($number === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/', $number) !== 1) {
            throw new InvalidArgumentException('Kundnummer saknas.');
        }
        $data = $this->request('GET', '/customers/' . rawurlencode($number));
        $customer = $data['Customer'] ?? $data;
        return is_array($customer) ? $customer : [];
    }

    /** Obokförda och bokförda fakturor för en kund. Bara läsning. */
    public function listInvoicesForCustomer(string $customerNumber): array
    {
        $customerNumber = trim($customerNumber);
        if ($customerNumber === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/', $customerNumber) !== 1) {
            throw new InvalidArgumentException('Kundnummer saknas.');
        }
        return $this->listAll('/invoices', 'Invoices', ['customernumber' => $customerNumber], 0);
    }

    /** Skriver bara organisationsnumret, normaliserat. Inga andra fält. */
    public function updateCustomerOrganisationNumber(string $number, string $organisationNumber): void
    {
        $number = trim($number);
        if ($number === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/', $number) !== 1) {
            throw new InvalidArgumentException('Kundnummer saknas.');
        }
        $this->request('PUT', '/customers/' . rawurlencode($number), [
            'Customer' => [
                'OrganisationNumber' => flow_orgnr_normalize($organisationNumber),
            ],
        ]);
    }

    /**
     * En sida av en Fortnox-lista. Bara GET. limit är 1–500.
     * Används av omsättningssynken så en delad värd kan fortsätta med cursor.
     *
     * @param array<string, mixed> $query
     * @return array{rows:list<array<string,mixed>>,pages:int,page:int}
     */
    public function listPage(string $path, string $key, array $query = [], int $page = 1, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $page = max(1, $page);
        $params = $query;
        $params['limit'] = $limit;
        $params['page'] = $page;
        $data = $this->request('GET', $path . '?' . http_build_query($params));
        $rows = [];
        foreach ((array) ($data[$key] ?? []) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        $pages = (int) ($data['MetaInformation']['@TotalPages'] ?? 1);

        return ['rows' => $rows, 'pages' => max(1, $pages), 'page' => $page];
    }

    /** Read-only: hämtar alla sidor av en Fortnox-lista (t.ex. /customers → Customers). */
    public function listAll(string $path, string $key, array $query = [], int $sleepUs = 250000): array
    {
        $out = [];
        $page = 1;
        do {
            $q = http_build_query($query + ['limit' => 500, 'page' => $page]);
            $data = $this->request('GET', $path . '?' . $q);
            foreach ((array) ($data[$key] ?? []) as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            $total = (int) ($data['MetaInformation']['@TotalPages'] ?? 1);
            $page++;
            if ($page <= $total && $sleepUs > 0) {
                usleep($sleepUs);
            }
        } while ($page <= $total && $page < 1000);
        return $out;
    }
}
