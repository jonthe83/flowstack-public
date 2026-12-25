<?php

/**
 * Grön teknik som ny ansökan och utläsning.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxGronTeknikNy
{
    /**
     * Ordern saknar ansökan: rader + green i en PUT, sedan en ansökan per ägare
     * (samma ordning som när en ny order skapas). Fel: raderna och typen
     * tillbaka, skapade ansökningar bort.
     *
     * @param list<array<string,mixed>> $afterRows
     * @param list<array<string,mixed>> $beforeRows
     * @param array<string,mixed> $liveBody
     * @param list<array<string,mixed>> $owners
     * @param array<string,mixed> $orderFields
     * @param array<string,bool> $liveIds
     */
    private function writeGreenTechAsNew(string $orderNumber, array $afterRows, array $beforeRows, array $liveBody, array $owners, array $orderFields, string $designation, array $liveIds): array
    {
        $types = array_keys(self::houseworkBases($afterRows));
        $designation = trim((string) ($liveBody['Comments'] ?? '')) !== '' && trim($designation) === '' ? trim((string) $liveBody['Comments']) : trim($designation);
        if ($designation === '') {
            throw new Exception(self::newTypeUiMessage('fastighetsbeteckning saknas', $types));
        }
        $applicants = [];
        $seen = [];
        foreach ($owners as $owner) {
            $name = is_array($owner) ? trim((string) ($owner['name'] ?? '')) : '';
            $pnr = is_array($owner) ? trim((string) ($owner['personnummer'] ?? '')) : '';
            $key = self::ownerSeenKey($name, $pnr);
            if ($name === '' || $pnr === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $applicants[] = ['name' => $name, 'personnummer' => $pnr];
        }
        if ($applicants === []) {
            return ['applies' => false];
        }
        $bases = self::houseworkBases($afterRows);
        $splits = self::greenTechSplits($bases, count($applicants), self::greenTechPossible($bases, count($applicants)));
        $path = '/orders/' . rawurlencode($orderNumber);
        $beforeType = strtolower(trim((string) ($liveBody['TaxReductionType'] ?? 'none')));
        try {
            $body = $orderFields;
            unset($body['OrderRows']);
            $body['TaxReductionType'] = 'green';
            $body['OrderRows'] = self::cleanOrderRows($afterRows, false, $liveIds);
            $this->request('PUT', $path, ['Order' => $body]);
            $posted = 0;
            foreach ($applicants as $i => $person) {
                $amounts = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
                if ($amounts === []) {
                    continue;
                }
                $this->request('POST', '/taxreductions', [
                    'TaxReduction' => [
                        'CustomerName' => $person['name'],
                        'SocialSecurityNumber' => $person['personnummer'],
                        'PropertyDesignation' => $designation,
                        'ReferenceDocumentType' => 'ORDER',
                        'ReferenceNumber' => $orderNumber,
                        'TaxReductionAmounts' => $amounts,
                    ],
                ]);
                $posted++;
            }
            if ($posted === 0) {
                throw new Exception('Ingen ansökan kunde skapas.');
            }
        } catch (Throwable $e) {
            $errors = [];
            try {
                foreach ($this->listTaxReductionsForOrder($orderNumber, $this->getOrder($orderNumber)) as $taxRow) {
                    $id = is_array($taxRow) ? trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? '')) : '';
                    if ($id !== '') {
                        $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
                    }
                }
            } catch (Throwable $e2) {
                $errors[] = $e2->getMessage();
            }
            try {
                $this->request('PUT', $path, ['Order' => ['TaxReductionType' => $beforeType !== '' ? $beforeType : 'none', 'OrderRows' => self::cleanOrderRows($beforeRows)]]);
            } catch (Throwable $e2) {
                $errors[] = 'raderna: ' . $e2->getMessage();
            }
            appLog('fortnox_gt_new_type_failed', ['account' => $this->account, 'orderNumber' => $orderNumber, 'types' => $types, 'error' => $e->getMessage(), 'restoreError' => implode('; ', $errors)]);
            throw new Exception(self::newTypeUiMessage($e->getMessage(), $types, implode('; ', $errors)));
        }
        return [
            'applies' => true,
            'order' => $this->getOrder($orderNumber),
            'asked' => (int) array_sum(self::greenTechPerTypeFromSplits($splits)),
            'types' => $types,
            'splits' => $splits,
        ];
    }

    /**
     * Rader utan fält som Fortnox räknar fram själv.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function cleanOrderRows(array $rows, bool $newRows = false, ?array $liveIds = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            unset($row['Total'], $row['ContributionPercent'], $row['ContributionValue']);
            $id = (string) ($row['RowId'] ?? '');
            // Bara skrivbara fält (live 23:08: «Fältet ReservedQuantity är
            // endast läsbart»). RowId bara när raden finns kvar på ordern.
            $keepId = !$newRows && $id !== '' && ($liveIds === null || isset($liveIds[$id]));
            $row = array_intersect_key($row, array_flip(self::WRITABLE_ROW_FIELDS));
            if ($keepId) {
                $row = ['RowId' => is_numeric($id) ? (int) $id : $id] + $row;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Tillbaka till raderna och ansökningarna före omskrivningen.
     * Tom sträng när allt stämmer igen, annars vad som inte gick.
     *
     * @param list<array<string,mixed>> $beforeRows
     * @param list<array{id?:string,name:string,personnummer:string,designation:string,key:string,amounts:list<array{WorkType:string,AskedAmount:int}>}> $snapshot
     * @param array{unmarked:bool,rows_written:bool} $state
     */
    private function restoreGreenTechRewrite(string $orderNumber, array $beforeRows, array $snapshot, array $state): string
    {
        $errors = [];
        $path = '/orders/' . rawurlencode($orderNumber);
        $current = [];
        try {
            [$current] = $this->hydrateTaxReductions($this->listTaxReductionsForOrder($orderNumber, $this->getOrder($orderNumber)));
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
        if ($state['rows_written'] || $state['unmarked']) {
            $body = ['OrderRows' => self::cleanOrderRows($beforeRows, !empty($state['rows_dropped']))];
            if ($state['unmarked']) {
                $body['TaxReductionType'] = 'green';
            }
            try {
                $this->request('PUT', $path, ['Order' => $body]);
            } catch (Throwable $e) {
                $errors[] = 'raderna: ' . $e->getMessage();
            }
        }
        $wanted = [];
        foreach ($snapshot as $person) {
            $wanted[$person['key']] = $person;
        }
        $have = [];
        foreach ($current as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $key = self::ownerSeenKey(
                trim((string) ($taxRow['CustomerName'] ?? '')),
                trim((string) ($taxRow['SocialSecurityNumber'] ?? ''))
            );
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            if (isset($wanted[$key])) {
                $have[$key] = true;
                if (self::taxAmountMap(self::taxReductionAmountRows($taxRow)) !== self::taxAmountMap($wanted[$key]['amounts'])) {
                    try {
                        $this->putTaxReductionAmounts($taxRow, $wanted[$key]['amounts']);
                    } catch (Throwable $e) {
                        $errors[] = $wanted[$key]['name'] . ': ' . $e->getMessage();
                    }
                }
                continue;
            }
            if ($id !== '') {
                try {
                    $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
        foreach ($snapshot as $person) {
            if (isset($have[$person['key']]) || $person['amounts'] === []) {
                continue;
            }
            try {
                $this->request('POST', '/taxreductions', [
                    'TaxReduction' => [
                        'CustomerName' => $person['name'],
                        'SocialSecurityNumber' => $person['personnummer'],
                        'PropertyDesignation' => $person['designation'],
                        'ReferenceDocumentType' => 'ORDER',
                        'ReferenceNumber' => $orderNumber,
                        'TaxReductionAmounts' => $person['amounts'],
                    ],
                ]);
            } catch (Throwable $e) {
                $errors[] = $person['name'] . ': ' . $e->getMessage();
            }
        }
        return implode('; ', array_values(array_unique($errors)));
    }

    /**
     * Läsning för kontroll: orderns summor och rader samt ansökan per person
     * och typ. Personnumrets fyra sista siffror visas inte.
     *
     * @return array<string,mixed>
     */
    public function greenTechReadout(string $orderNumber): array
    {
        $live = $this->getOrder($orderNumber);
        $body = is_array($live['Order'] ?? null) ? $live['Order'] : $live;
        $rows = [];
        foreach (is_array($body['OrderRows'] ?? null) ? $body['OrderRows'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = array_intersect_key($row, array_flip([
                'RowId', 'ArticleNumber', 'Description', 'DeliveredQuantity', 'Price', 'PriceExcludingVAT',
                'Total', 'TotalExcludingVAT', 'VAT', 'HouseWork', 'HouseWorkType', 'HouseWorkHoursToReport',
            ]));
        }
        [$hydrated] = $this->hydrateTaxReductions($this->listTaxReductionsForOrder($orderNumber, $live));
        $people = [];
        foreach ($hydrated as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $pnr = trim((string) ($taxRow['SocialSecurityNumber'] ?? ''));
            $people[] = [
                'Id' => (string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''),
                'ReferenceDocumentType' => (string) ($taxRow['ReferenceDocumentType'] ?? ''),
                'ReferenceNumber' => (string) ($taxRow['ReferenceNumber'] ?? ''),
                'CustomerName' => (string) ($taxRow['CustomerName'] ?? ''),
                'SocialSecurityNumber' => $pnr !== '' ? substr($pnr, 0, max(0, strlen($pnr) - 4)) . 'XXXX' : '',
                'PropertyDesignation' => (string) ($taxRow['PropertyDesignation'] ?? ''),
                'AskedAmount' => self::taxReductionAskedSum($taxRow),
                'TaxReductionAmounts' => self::taxReductionAmountRows($taxRow),
            ];
        }
        $articles = [];
        foreach (['charging', 'battery', 'solar', 'material'] as $key) {
            $articles[$key] = trim((string) ($this->articles[$key] ?? ''));
        }
        return [
            'order' => array_intersect_key($body, array_flip([
                'DocumentNumber', 'VATIncluded', 'Net', 'Total', 'TotalVAT', 'RoundOff', 'TaxReduction',
                'TaxReductionType', 'BasisTaxReduction', 'HouseWork', 'TotalToPay', 'Cancelled', 'InvoiceReference',
            ])),
            'rows' => $rows,
            'tax_reductions' => $people,
            'asked_by_type' => self::greenTechAskedByType($hydrated),
            'possible_by_type' => self::greenTechPossibleByType(self::houseworkBases(is_array($body['OrderRows'] ?? null) ? $body['OrderRows'] : [])),
            'articles' => $articles,
        ];
    }
}
