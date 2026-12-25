<?php

/**
 * Köporder: rader, plan, skapa och uppdatera.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxKopOrder
{
    public function kopOrderRow(string $kind, int $price): array
    {
        $rows = $this->kopOrderRows($kind, $price > 0 ? $price : 1, '');
        if ($rows === []) {
            throw new Exception('Välj Laddbox, Batteri eller Solceller.');
        }
        return $rows[0];
    }

    /** @param array<string,mixed> $logical */
    private function materializeKopRow(array $logical): array
    {
        $qty = (int) ($logical['qty'] ?? 1);
        if ($qty < 1) {
            $qty = 1;
        }
        $line = (int) ($logical['price'] ?? 0);
        $row = [
            'DeliveredQuantity' => $qty,
            'Price' => intdiv($line, $qty),
            'Description' => (string) ($logical['desc'] ?? ''),
        ];
        $articleKey = trim((string) ($logical['article'] ?? ''));
        $article = $articleKey !== '' ? trim((string) ($this->articles[$articleKey] ?? '')) : '';
        if ($article !== '') {
            $row['ArticleNumber'] = $article;
        } elseif ($articleKey !== '' && preg_match('/^\d+$/', $articleKey) === 1) {
            $row['ArticleNumber'] = $articleKey;
        }
        $hw = $logical['hw'] ?? null;
        if (is_string($hw) && $hw !== '') {
            $row['HouseWork'] = true;
            $row['HouseWorkType'] = $hw;
            $mapped = self::houseWorkHours($hw);
            $hours = $mapped > 0 ? $mapped : (int) ($logical['hours'] ?? 0);
            if ($hours > 0) {
                $row['HouseWorkHoursToReport'] = $hours;
            }
        }
        return $row;
    }

    /**
     * Rader som skickas till Fortnox. Kalkylens råa rader kan lämna en negativ
     * schablon (Övrig kostnad) när kundpriset ligger under det taket rymmer
     * med en sökande. rows_for_payable flyttar resten till en tillåten rad
     * så Att betala fortfarande är kundpriset och ingen kategori summerar negativt.
     *
     * @param array<string,mixed> $purchase
     */
    public function kopOrderRows(string $kind, int $price, string $installWhat = '', array $purchase = []): array
    {
        if (!function_exists('flow_offert_rows_for_payable')) {
            require_once dirname(__DIR__, 2) . '/src/offert.php';
        }
        try {
            $logical = flow_offert_rows_for_payable($kind, $price, $installWhat, $purchase);
            $rows = $this->kopRowsFromLogical($logical);
            flow_offert_assert_category_sums($rows, $price);
        } catch (InvalidArgumentException $e) {
            throw new Exception($e->getMessage());
        }
        return $rows;
    }

    /**
     * Samma materialisering som kopOrderRows: artikelnyckel, antal, à-pris och
     * husarbete. Öresresten när à-pris × antal inte går jämnt upp stannar på
     * den raden: antal−1 behåller à-priset och en ny rad med antal 1 bär resten.
     * Resten flyttas inte till en annan rad. Husarbetstimmar ligger bara på
     * den första delen, så de inte rapporteras två gånger.
     *
     * @param list<array<string,mixed>> $logical
     * @return list<array<string,mixed>>
     */
    public function kopRowsFromLogical(array $logical): array
    {
        $out = [];
        foreach ($logical as $row) {
            if (!is_array($row)) {
                continue;
            }
            $built = $this->materializeKopRow($row);
            $qty = (int) ($built['DeliveredQuantity'] ?? 1);
            $unit = (int) ($built['Price'] ?? 0);
            $line = (int) ($row['price'] ?? 0);
            $remainder = $line - ($unit * $qty);
            if ($remainder !== 0 && $qty > 1) {
                $built['DeliveredQuantity'] = $qty - 1;
                $tail = $built;
                $tail['DeliveredQuantity'] = 1;
                $tail['Price'] = $unit + $remainder;
                unset($tail['HouseWorkHoursToReport']);
                $out[] = $built;
                $out[] = $tail;
                continue;
            }
            $out[] = $built;
        }
        return $out;
    }

    /**
     * Samma orderrad och skattereduktion som createKopOrder skickar.
     * Ingen träff mot Fortnox.
     *
     * @param array<string,mixed> $input
     * @return array{order:array<string,mixed>,owners:list<array<string,string>>,fastighet:string,total:int,deduction:list<array{applicant:int,amount:int}>,housework:list<array{applicant:int,amounts:list<array{type:string,amount:int}>}>,deduction_total:int,amount_to_pay:int}
     */
    public function kopExportPlan(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $pnr = trim((string) ($input['personnummer'] ?? ''));
        $kind = trim((string) ($input['kind'] ?? ''));
        $price = (int) ($input['price'] ?? $input['kundpris'] ?? 0);
        $installWhat = trim((string) ($input['install_what'] ?? ''));
        if ($name === '') {
            throw new Exception('Huvudsökande saknas.');
        }
        if ($pnr === '') {
            throw new Exception('Personnummer saknas.');
        }
        $fastighet = $this->requirePropertyDesignation((string) ($input['fastighetsbeteckning'] ?? ''));
        $rows = $this->kopOrderRows($kind, $price, $installWhat, $input);
        $address = $input['address'] ?? [];
        if (!is_array($address)) {
            $address = self::collectAddress(['address' => (string) $address]);
        } else {
            $address = self::collectAddress($address) ?: $address;
        }
        if ($address === []) {
            $address = self::collectAddressFromOwners($input);
        }
        $owners = self::requireOwners($input);
        if ($owners === []) {
            $owners = [['name' => $name, 'personnummer' => $pnr]];
        }
        $order = [
            'TaxReductionType' => 'green',
            'YourReference' => $name,
            'Comments' => $fastighet,
            'OrderRows' => $rows,
        ];
        $customerNumber = trim((string) ($input['fortnox_customer'] ?? ''));
        if ($customerNumber !== '') {
            $order['CustomerNumber'] = $customerNumber;
        }
        $delivery = flow_fortnox_delivery_ymd((string) ($input['delivery_date'] ?? ''));
        if ($delivery !== '') {
            $order['DeliveryDate'] = $delivery;
        }
        $order = $this->withOrderAddress($order, $address);
        $people = max(1, count($owners));
        $bases = self::houseworkBases($rows);
        $perType = self::greenTechClampToPeopleCap(self::greenTechPossibleByType($bases), $people);
        $splits = self::greenTechSplitsFromTypes($perType, $people);
        $deduction = [];
        $housework = [];
        $deductionTotal = 0;
        foreach ($splits as $index => $amounts) {
            $sum = 0;
            $lines = [];
            if (is_array($amounts)) {
                foreach ($amounts as $amount) {
                    if (!is_array($amount)) {
                        continue;
                    }
                    $asked = (int) ($amount['AskedAmount'] ?? 0);
                    $sum += $asked;
                    if ($asked > 0) {
                        $lines[] = [
                            'type' => (string) ($amount['WorkType'] ?? ''),
                            'amount' => $asked,
                        ];
                    }
                }
            }
            $deduction[] = ['applicant' => $index + 1, 'amount' => $sum];
            $housework[] = ['applicant' => $index + 1, 'amounts' => $lines];
            $deductionTotal += $sum;
        }
        $total = 0;
        foreach ($rows as $line) {
            $qty = (int) ($line['DeliveredQuantity'] ?? 1);
            if ($qty < 1) {
                $qty = 1;
            }
            $total += (int) ($line['Price'] ?? 0) * $qty;
        }
        self::assertGreenTechPayload($input, $rows, $deductionTotal);
        return [
            'order' => $order,
            'owners' => $owners,
            'fastighet' => $fastighet,
            'total' => $total,
            'deduction' => $deduction,
            'housework' => $housework,
            'deduction_total' => $deductionTotal,
            'amount_to_pay' => max(0, $total - $deductionTotal),
        ];
    }

    /**
     * Grön teknik på ordern kräver husarbete och ett avdrag i underlaget.
     * Annars skapas ingen faktura.
     *
     * @param array<string,mixed> $input
     * @param list<array<string,mixed>> $rows
     */
    public static function assertGreenTechPayload(array $input, array $rows, ?int $deductionTotal = null): void
    {
        $kind = trim((string) ($input['kind'] ?? ''));
        $price = (int) ($input['price'] ?? $input['kundpris'] ?? 0);
        if (!in_array($kind, ['laddbox', 'batteri', 'sol'], true) || $price <= 0) {
            return;
        }
        $hasHouseWork = false;
        foreach ($rows as $line) {
            if (!is_array($line)) {
                continue;
            }
            $type = trim((string) ($line['HouseWorkType'] ?? ''));
            if ($type !== '' && !self::houseworkRowSkipped($line)) {
                $hasHouseWork = true;
                break;
            }
        }
        if ($deductionTotal === null) {
            $people = 1;
            $owners = $input['owners'] ?? [];
            if (is_array($owners) && $owners !== []) {
                $people = max(1, count($owners));
            }
            $deductionTotal = self::greenTechPossible(self::houseworkBases($rows), $people);
        }
        if (!$hasHouseWork || $deductionTotal <= 0) {
            throw new InvalidArgumentException('Ordern har grön teknik men underlaget saknar skattereduktion.');
        }
    }

    public function cancelOrder(string $orderNumber): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        return $this->request('PUT', '/orders/' . rawurlencode($orderNumber) . '/cancel');
    }

    public function createKopOrder(array $input): array
    {
        flow_fortnox_strict_throw($input);
        // Testspärren prövas på både radens kopia och kontakten: test om någon av dem är test.
        $rawInput = $input;
        $input = flow_fortnox_sole_customer_input($input);
        $probeRaw = flow_fortnox_input_is_test($rawInput);
        $probe = flow_fortnox_input_is_test($input);
        if (empty($probe['test']) && !empty($probeRaw['test'])) {
            $probe = $probeRaw;
        }
        if (!empty($probe['test'])) {
            flow_fortnox_log_test_skip($probe);

            return flow_fortnox_test_order_result();
        }
        $kind = trim((string) ($input['kind'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $pnr = trim((string) ($input['personnummer'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $phone = trim((string) ($input['phone'] ?? ''));
        $fastighet = trim((string) ($input['fastighetsbeteckning'] ?? ''));
        $price = (int) ($input['price'] ?? $input['kundpris'] ?? 0);
        $installWhat = trim((string) ($input['install_what'] ?? ''));
        if ($name === '') {
            throw new Exception('Huvudsökande saknas.');
        }
        if ($pnr === '') {
            throw new Exception('Personnummer saknas.');
        }
        $plan = $this->kopExportPlan($input);
        $owners = $plan['owners'];
        $fastighet = $plan['fastighet'];
        $owner = ['name' => $name, 'personnummer' => $pnr];
        $address = $input['address'] ?? [];
        if (!is_array($address)) {
            $address = self::collectAddress(['address' => (string) $address]);
        } else {
            $address = self::collectAddress($address) ?: $address;
        }
        if ($address === []) {
            $address = self::collectAddressFromOwners($input);
        }
        $customerNumber = $this->findOrCreateCustomer($owner, $email, $phone, $address);
        $order = $plan['order'];
        $order['CustomerNumber'] = $customerNumber;
        $payload = [
            'Order' => $order,
        ];
        try {
            $created = $this->request('POST', '/orders', $payload);
        } catch (Exception $e) {
            if (!$this->isMissingOrInactiveError($e->getMessage())) {
                throw $e;
            }
            $skip = [$customerNumber => true];
            $next = $this->findOrCreateCustomer($owner, $email, $phone, $address, $skip);
            if ($next === '' || $next === $customerNumber) {
                $next = $this->createPrivateCustomer($name, $pnr, $email, $phone, $address);
            }
            if ($next === '' || $next === $customerNumber) {
                throw $e;
            }
            $customerNumber = $next;
            $payload['Order']['CustomerNumber'] = $customerNumber;
            $created = $this->request('POST', '/orders', $payload);
        }
        $number = trim((string) ($created['Order']['DocumentNumber'] ?? ''));
        if ($number === '') {
            throw new Exception('Fortnox skapade ingen order');
        }
        $tax = $this->writeTaxReductionPropertyDesignation($owners, $fastighet, $number, true);
        return [
            'customerNumber' => $customerNumber,
            'orderNumber' => $number,
            'taxReductions' => $tax['count'],
            'taxReductionError' => $tax['error'],
        ];
    }

    public function updateKopOrder(string $orderNumber, array $input): array
    {
        flow_fortnox_strict_throw($input);
        // Testspärren prövas på både radens kopia och kontakten: test om någon av dem är test.
        $rawInput = $input;
        $input = flow_fortnox_sole_customer_input($input);
        $probeRaw = flow_fortnox_input_is_test($rawInput, $orderNumber);
        $probe = flow_fortnox_input_is_test($input, $orderNumber);
        if (empty($probe['test']) && !empty($probeRaw['test'])) {
            $probe = $probeRaw;
        }
        if (!empty($probe['test'])) {
            flow_fortnox_log_test_skip($probe);

            return flow_fortnox_test_order_result();
        }
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        $kind = trim((string) ($input['kind'] ?? ''));
        $price = (int) ($input['price'] ?? $input['kundpris'] ?? 0);
        $installWhat = trim((string) ($input['install_what'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $pnr = trim((string) ($input['personnummer'] ?? ''));
        $fastighet = $this->requirePropertyDesignation((string) ($input['fastighetsbeteckning'] ?? ''));
        $rows = $this->kopOrderRows($kind, $price, $installWhat, $input);
        self::assertGreenTechPayload($input, $rows);
        $order = [
            'OrderRows' => $rows,
            'Comments' => $fastighet,
        ];
        if ($name !== '') {
            $order['YourReference'] = $name;
        }
        $customerNumber = trim((string) ($input['fortnox_customer'] ?? ''));
        $address = $input['address'] ?? [];
        if (!is_array($address)) {
            $address = self::collectAddress(['address' => (string) $address]);
        } else {
            $address = self::collectAddress($address) ?: $address;
        }
        if ($name !== '' && $pnr !== '') {
            $email = trim((string) ($input['email'] ?? ''));
            $phone = trim((string) ($input['phone'] ?? ''));
            $customerNumber = $this->findOrCreateCustomer([
                'name' => $name,
                'personnummer' => $pnr,
            ], $email, $phone, $address);
            if ($customerNumber !== '') {
                $order['CustomerNumber'] = $customerNumber;
            }
        }
        $owners = self::requireOwners($input);
        if ($owners === [] && $name !== '' && $pnr !== '') {
            $owners = [['name' => $name, 'personnummer' => $pnr]];
        }
        $order['TaxReductionType'] = 'green';
        $delivery = flow_fortnox_delivery_ymd((string) ($input['delivery_date'] ?? ''));
        if ($delivery !== '') {
            $order['DeliveryDate'] = $delivery;
        }
        $order = $this->withOrderAddress($order, $address);
        // Ny grön teknik-typ på en order med ansökan: samma omskrivning som Fakturering.
        // Fastighetsbeteckningen följer med även när Fortnox-ordern saknar ansökan och kommentar.
        $rewrite = $this->rewriteRowsWithNewGreenTechTypes($orderNumber, $rows, $owners, array_diff_key($order, ['OrderRows' => true]), $fastighet);
        if (!empty($rewrite['applies']) && is_array($rewrite['order'] ?? null)) {
            $updated = $rewrite['order'];
        } else {
            $updated = $this->request('PUT', '/orders/' . rawurlencode($orderNumber), [
                'Order' => $order,
            ]);
        }
        $number = trim((string) ($updated['Order']['DocumentNumber'] ?? $orderNumber));
        $customerNumber = trim((string) ($updated['Order']['CustomerNumber'] ?? $customerNumber));
        $tax = $this->writeTaxReductionPropertyDesignation($owners, $fastighet, $number !== '' ? $number : $orderNumber, true);
        return [
            'customerNumber' => $customerNumber,
            'orderNumber' => $number !== '' ? $number : $orderNumber,
            'taxReductions' => $tax['count'],
            'taxReductionError' => $tax['error'],
            'updated' => true,
        ];
    }
}
