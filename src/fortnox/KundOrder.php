<?php

/**
 * Kund och order: adress, skapa och hitta.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxKundOrder
{
    private function putCustomerAddress(string $number, array $address): void
    {
        $fields = $this->addressFields($address);
        if ($number === '' || $fields === []) {
            return;
        }
        $this->request('PUT', '/customers/' . rawurlencode($number), ['Customer' => $fields]);
    }

    private function createPrivateCustomer(string $name, string $pnr, string $email, string $phone, array $address = []): string
    {
        $customer = [
            'Name' => $name,
            'Type' => 'PRIVATE',
            'OrganisationNumber' => flow_orgnr_normalize($pnr),
        ];
        if ($email !== '') {
            $customer['Email'] = $email;
        }
        if ($phone !== '') {
            $customer['Phone1'] = $phone;
        }
        $customer = array_merge($customer, $this->addressFields($address));
        $created = $this->request('POST', '/customers', ['Customer' => $customer]);
        return $this->customerNumber(is_array($created['Customer'] ?? null) ? $created['Customer'] : $created);
    }

    public function findOrCreateCustomer(array $owner, string $email, string $phone, array $address = [], array $skip = []): string
    {
        $probe = flow_fortnox_test_lead_probe([
            'email' => $email,
            'phone' => $phone,
            'names' => [trim((string) ($owner['name'] ?? ''))],
        ]);
        if (!empty($probe['test'])) {
            flow_fortnox_log_test_skip($probe);

            return 'TEST';
        }
        $pnr = trim((string) ($owner['personnummer'] ?? ''));
        $name = trim((string) ($owner['name'] ?? ''));
        try {
            $found = $this->searchCustomersByPnr($pnr);
        } catch (Exception $e) {
            if (!$this->isMissingOrInactiveError($e->getMessage())) {
                throw $e;
            }
            $found = [];
        }
        $active = $this->pickHighestActive($found, $skip);
        if ($active !== '') {
            try {
                $this->putCustomerAddress($active, $address);
            } catch (Throwable $e) {
                appLog('fortnox_customer_address_skipped', [
                    'account' => $this->account,
                    'customerNumber' => $active,
                    'error' => $e->getMessage(),
                ]);
            }
            return $active;
        }
        try {
            $number = $this->createPrivateCustomer($name, $pnr, $email, $phone, $address);
            if ($number !== '') {
                return $number;
            }
        } catch (Exception $e) {
            try {
                $found = $this->searchCustomersByPnr($pnr);
            } catch (Exception $searchError) {
                if (!$this->isMissingOrInactiveError($searchError->getMessage())) {
                    throw $e;
                }
                $found = [];
            }
            $again = $this->pickHighestActive($found, $skip);
            if ($again === '') {
                $again = $this->pickHighestExisting($found, $skip);
            }
            if ($again !== '') {
                try {
                    $this->putCustomerAddress($again, $address);
                } catch (Throwable $putError) {
                    appLog('fortnox_customer_address_skipped', [
                        'account' => $this->account,
                        'customerNumber' => $again,
                        'error' => $putError->getMessage(),
                    ]);
                }
                return $again;
            }
            throw $e;
        }
        throw new Exception('Fortnox skapade ingen kund');
    }

    public function createOrder(string $customerNumber, string $fastighetsbeteckning, string $customerName, array $address = []): string
    {
        $probe = flow_fortnox_test_lead_probe([
            'names' => [$customerName],
            'fortnox_customer' => $customerNumber,
        ]);
        if (!empty($probe['test'])) {
            flow_fortnox_log_test_skip($probe);

            return 'TEST';
        }
        $fastighetsbeteckning = $this->requirePropertyDesignation($fastighetsbeteckning);
        $hw = [
            'charging' => 'CHARGINGSTATIONELECTRICVEHICLE',
            'solar' => 'SOLARCELLS',
            'battery' => 'STORAGESELFPRODUCEDELECTRICITY',
        ];
        $rows = [];
        foreach ($hw as $key => $type) {
            $article = trim((string) ($this->articles[$key] ?? ''));
            if ($article === '') {
                continue;
            }
            $rows[] = [
                'ArticleNumber' => $article,
                'DeliveredQuantity' => 1,
                'HouseWork' => true,
                'HouseWorkType' => $type,
            ];
        }
        foreach (['material', 'labor'] as $key) {
            $article = trim((string) ($this->articles[$key] ?? ''));
            if ($article === '') {
                continue;
            }
            $rows[] = [
                'ArticleNumber' => $article,
                'DeliveredQuantity' => 1,
            ];
        }
        $order = [
            'CustomerNumber' => $customerNumber,
            'TaxReductionType' => 'green',
            'YourReference' => $customerName,
            'Comments' => $fastighetsbeteckning,
            'OrderRows' => $rows,
        ];
        $order = $this->withOrderAddress($order, $address);
        $created = $this->request('POST', '/orders', [
            'Order' => $order,
        ]);
        $number = trim((string) ($created['Order']['DocumentNumber'] ?? ''));
        if ($number === '') {
            throw new Exception('Fortnox skapade ingen order');
        }
        return $number;
    }
}
