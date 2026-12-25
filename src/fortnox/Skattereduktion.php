<?php

/**
 * Skattereduktion: uppslag, belopp och koppling.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxSkattereduktion
{
    private function apiPathFromUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        if (str_starts_with($path, '/3/')) {
            $path = substr($path, 2);
        } elseif ($path === '/3') {
            $path = '/';
        }
        if ($path === '') {
            return '';
        }
        return $query !== '' ? $path . '?' . $query : $path;
    }

    private function taxReductionsFromResponse(array $data): array
    {
        $list = $data['TaxReductions'] ?? $data['TaxReduction'] ?? [];
        if ($list === []) {
            return [];
        }
        if (isset($list['Id']) || isset($list['id']) || isset($list['PropertyDesignation'])) {
            return [$list];
        }
        return is_array($list) ? $list : [];
    }

    /**
     * Ansökningar som uttryckligen hör till just den här ordern: samma ReferenceNumber och
     * ReferenceDocumentType tom eller ORDER. Orderns @urlTaxReductionList kan ge en ofiltrerad lista,
     * så alla anropare (skapa, skriva, rensa, felrätta) får bara den egna orderns rader.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private static function ownTaxReductions(string $orderNumber, array $rows): array
    {
        $orderNumber = trim($orderNumber);
        $own = [];
        foreach ($rows as $row) {
            if (!is_array($row) || $orderNumber === '' || trim((string) ($row['ReferenceNumber'] ?? '')) !== $orderNumber) {
                continue;
            }
            $refType = strtoupper(trim((string) ($row['ReferenceDocumentType'] ?? '')));
            if ($refType !== '' && $refType !== 'ORDER') {
                continue;
            }
            $own[] = $row;
        }

        return $own;
    }

    private function listTaxReductionsForOrder(string $orderNumber, array $orderResponse): array
    {
        $order = is_array($orderResponse['Order'] ?? null) ? $orderResponse['Order'] : $orderResponse;
        $listUrl = trim((string) ($order['@urlTaxReductionList'] ?? ''));
        if ($listUrl !== '') {
            $path = $this->apiPathFromUrl($listUrl);
            if ($path !== '') {
                $all = $this->taxReductionsFromResponse($this->request('GET', $path));
                $own = self::ownTaxReductions($orderNumber, $all);
                if ($own !== []) {
                    return $own;
                }
                if ($all === []) {
                    return [];
                }
                $hasRef = false;
                foreach ($all as $row) {
                    if (is_array($row) && trim((string) ($row['ReferenceNumber'] ?? '')) !== '') {
                        $hasRef = true;
                        break;
                    }
                }
                if (!$hasRef) {
                    throw new Exception('Skattereduktionslistan saknar ReferenceNumber, kan inte avgöra vilka ansökningar som hör till ordern.');
                }
                // URL-svaret kan vara en sida av alla ordrars ansökningar: den sidade fallbacken avgör.
            }
        }
        $matched = [];
        $page = 1;
        do {
            $data = $this->request('GET', '/taxreductions?filter=orders&limit=100&page=' . $page);
            foreach (self::ownTaxReductions($orderNumber, $this->taxReductionsFromResponse($data)) as $row) {
                $matched[] = $row;
            }
            $meta = is_array($data['MetaInformation'] ?? null) ? $data['MetaInformation'] : [];
            $totalPages = (int) ($meta['@TotalPages'] ?? $meta['TotalPages'] ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= 20);
        return $matched;
    }

    /**
     * @param list<array{WorkType?:string,AskedAmount?:int}> $amounts
     * @return array<string,int>
     */
    private static function taxAmountMap(array $amounts): array
    {
        $map = [];
        foreach (self::positiveTaxAmounts($amounts) as $amount) {
            $type = $amount['WorkType'];
            $map[$type] = ($map[$type] ?? 0) + $amount['AskedAmount'];
        }
        ksort($map);
        return $map;
    }

    /**
     * Sänk belopp som ligger över målet. En typ som målet inte har lämnas,
     * så Fortnox inte får en nollad arbetstyp.
     *
     * @param list<array{WorkType?:string,AskedAmount?:int}> $current
     * @param list<array{WorkType?:string,AskedAmount?:int}> $target
     * @return list<array{WorkType:string,AskedAmount:int}>
     */
    private static function taxAmountsCappedTo(array $current, array $target): array
    {
        $cur = self::taxAmountMap($current);
        $tgt = self::taxAmountMap($target);
        $out = [];
        foreach ($cur as $type => $asked) {
            $amount = array_key_exists($type, $tgt) ? min($asked, $tgt[$type]) : $asked;
            if ($amount > 0) {
                $out[] = ['WorkType' => $type, 'AskedAmount' => $amount];
            }
        }
        return $out;
    }

    /** @param list<array{WorkType:string,AskedAmount:int}> $amounts */
    private function putTaxReductionAmounts(array $taxRow, array $amounts): void
    {
        $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
        if ($id === '' || $amounts === []) {
            return;
        }
        $body = ['TaxReductionAmounts' => array_values($amounts)];
        $designation = trim((string) ($taxRow['PropertyDesignation'] ?? ''));
        if ($designation !== '') {
            $body['PropertyDesignation'] = $designation;
        }
        $this->request('PUT', '/taxreductions/' . rawurlencode($id), [
            'TaxReduction' => $body,
        ]);
    }

    /**
     * Saknad medsökande på en order som redan har grön teknik.
     * Befintliga ansökningar sänks till sin nya andel innan någon ny
     * ansökan skapas, annars överskrider arbetstypen möjligt belopp.
     *
     * @param list<array<string,mixed>> $owners
     * @param list<array<string,mixed>> $existing
     * @param array<string,float> $prices
     */
    private function addMissingOwnerTaxReductions(array $owners, array $existing, string $fastighetsbeteckning, string $orderNumber, array $prices): int
    {
        [$hydrated] = $this->hydrateTaxReductions($existing);
        $eligible = [];
        $seen = [];
        foreach ($owners as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $name = trim((string) ($owner['name'] ?? ''));
            $pnr = trim((string) ($owner['personnummer'] ?? ''));
            if ($name === '' || $pnr === '') {
                continue;
            }
            $key = self::ownerSeenKey($name, $pnr);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $eligible[] = ['name' => $name, 'personnummer' => $pnr, 'key' => $key];
        }
        if ($eligible === []) {
            throw new Exception('Saknas person för skattereduktion.');
        }
        $n = count($eligible);
        $splits = self::greenTechSplits($prices, $n, self::greenTechPossible($prices, $n));
        $byKey = [];
        foreach ($hydrated as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $name = trim((string) ($taxRow['CustomerName'] ?? $taxRow['name'] ?? ''));
            $pnr = trim((string) ($taxRow['SocialSecurityNumber'] ?? $taxRow['personnummer'] ?? ''));
            if ($name === '' && $pnr === '') {
                continue;
            }
            $key = self::ownerSeenKey($name, $pnr);
            if (!isset($byKey[$key])) {
                $byKey[$key] = $taxRow;
            }
        }
        $raises = [];
        foreach ($eligible as $i => $owner) {
            $taxRow = $byKey[$owner['key']] ?? null;
            if (!is_array($taxRow)) {
                continue;
            }
            $target = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
            $current = self::taxReductionAmountRows($taxRow);
            $lowered = self::taxAmountsCappedTo($current, $target);
            // En typ som finns på raderna men saknas hos personen får sin andel
            // direkt. Annars svarar Fortnox «får inte vara 0» för typen.
            $loweredMap = self::taxAmountMap($lowered);
            foreach (self::taxAmountMap($target) as $type => $amount) {
                if (!isset($loweredMap[$type]) && $amount > 0) {
                    $lowered[] = ['WorkType' => $type, 'AskedAmount' => $amount];
                }
            }
            if (self::taxAmountMap($current) !== self::taxAmountMap($lowered)) {
                $this->putTaxReductionAmounts($taxRow, $lowered);
            }
            if (self::taxAmountMap($lowered) !== self::taxAmountMap($target)) {
                $raises[] = [$taxRow, $target];
            }
        }
        $created = 0;
        foreach ($eligible as $i => $owner) {
            if (isset($byKey[$owner['key']])) {
                continue;
            }
            $target = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
            if ($target === []) {
                continue;
            }
            try {
                $this->request('POST', '/taxreductions', [
                    'TaxReduction' => [
                        'CustomerName' => $owner['name'],
                        'SocialSecurityNumber' => $owner['personnummer'],
                        'PropertyDesignation' => $fastighetsbeteckning,
                        'ReferenceDocumentType' => 'ORDER',
                        'ReferenceNumber' => $orderNumber,
                        'TaxReductionAmounts' => $target,
                    ],
                ]);
            } catch (Throwable $e) {
                if (!$this->putRelistedTaxReductions($e->getMessage(), $orderNumber, $splits)) {
                    if (self::isTaxReductionMustUpdate($e->getMessage())) {
                        throw new Exception('Orderraderna är inte märkta för husarbete, så skattereduktionen kan inte skapas.');
                    }
                    throw $e;
                }
            }
            $created++;
        }
        foreach ($raises as [$taxRow, $target]) {
            if ($target === []) {
                continue;
            }
            $this->putTaxReductionAmounts($taxRow, $target);
        }
        if ($created === 0 && $hydrated === []) {
            throw new Exception('Kunde inte skapa skattereduktion med PropertyDesignation.');
        }
        return $created > 0 ? $created : count($hydrated);
    }

    private function attachTaxReductions(array $owners, string $fastighetsbeteckning, string $orderNumber, bool $forKop = false): int
    {
        $fastighetsbeteckning = $this->requirePropertyDesignation($fastighetsbeteckning);
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        $order = $this->request('GET', '/orders/' . rawurlencode($orderNumber));
        $existing = $this->listTaxReductionsForOrder($orderNumber, $order);
        $touched = 0;
        $hasDesignation = false;
        $covered = [];
        foreach ($existing as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['Id'] ?? $row['id'] ?? ''));
            $current = trim((string) ($row['PropertyDesignation'] ?? ''));
            $coveredName = trim((string) ($row['CustomerName'] ?? $row['name'] ?? ''));
            $coveredPnr = trim((string) ($row['SocialSecurityNumber'] ?? $row['personnummer'] ?? ''));
            if ($coveredName !== '' || $coveredPnr !== '') {
                $covered[self::ownerSeenKey($coveredName, $coveredPnr)] = true;
            }
            if ($id !== '' && $current !== $fastighetsbeteckning) {
                $this->request('PUT', '/taxreductions/' . rawurlencode($id), [
                    'TaxReduction' => [
                        'PropertyDesignation' => $fastighetsbeteckning,
                    ],
                ]);
                $current = $fastighetsbeteckning;
                $touched++;
            }
            if ($current === $fastighetsbeteckning) {
                $hasDesignation = true;
            }
        }
        if (!$forKop) {
            if ($existing === []) {
                $prices = $this->extractHWPrices($order);
                $touched = $this->createTaxReductions($owners, $fastighetsbeteckning, $orderNumber, $prices);
                $hasDesignation = $touched > 0;
            }
            if (!$hasDesignation) {
                throw new Exception('TaxReduction.PropertyDesignation kunde inte sättas från fastighetsbeteckning.');
            }
            return $touched > 0 ? $touched : count($existing);
        }
        $missing = [];
        foreach ($owners as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $name = trim((string) ($owner['name'] ?? ''));
            $pnr = trim((string) ($owner['personnummer'] ?? ''));
            if ($name === '' && $pnr === '') {
                continue;
            }
            if ($name === '' || $pnr === '') {
                throw new Exception('Personnummer saknas för medsökande' . ($name !== '' ? ' (' . $name . ')' : '') . '.');
            }
            if (!isset($covered[self::ownerSeenKey($name, $pnr)])) {
                $missing[] = ['name' => $name, 'personnummer' => $pnr];
            }
        }
        if ($missing !== []) {
            $prices = $this->extractHWPrices($order);
            if ($existing !== []) {
                // Befintlig ansökan håller ofta hela det gamla beloppet.
                // Sänk den först, posta sedan den saknade andelen.
                $created = $this->addMissingOwnerTaxReductions($owners, $existing, $fastighetsbeteckning, $orderNumber, $prices);
            } else {
                $splitAmong = 0;
                foreach ($owners as $owner) {
                    if (!is_array($owner)) {
                        continue;
                    }
                    $name = trim((string) ($owner['name'] ?? ''));
                    $pnr = trim((string) ($owner['personnummer'] ?? ''));
                    if ($name !== '' && $pnr !== '') {
                        $splitAmong++;
                    }
                }
                $created = $this->createTaxReductions($missing, $fastighetsbeteckning, $orderNumber, $prices, $splitAmong);
            }
            $touched += $created;
            $hasDesignation = $hasDesignation || $created > 0;
        }
        if (!$hasDesignation) {
            throw new Exception('TaxReduction.PropertyDesignation kunde inte sättas från fastighetsbeteckning.');
        }
        return $touched > 0 ? $touched : count($existing);
    }

    /** @return array{count:int,error:string} */
    private function writeTaxReductionPropertyDesignation(array $owners, string $fastighetsbeteckning, string $orderNumber, bool $forKop = false): array
    {
        try {
            return [
                'count' => $this->attachTaxReductions($owners, $fastighetsbeteckning, $orderNumber, $forKop),
                'error' => '',
            ];
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if ($orderNumber !== '' && !str_contains($message, $orderNumber)) {
                $message = 'Fortnox-order ' . $orderNumber . ': ' . $message;
            }
            appLog('tax_reduction_failed', [
                'account' => $this->account,
                'orderNumber' => $orderNumber,
                'error' => $message,
            ]);
            return [
                'count' => 0,
                'error' => $message,
            ];
        }
    }
}
