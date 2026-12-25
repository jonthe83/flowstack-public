<?php

/**
 * Faktura: skattereduktion, kredit, skapa och avbryt.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxFakturaSkatt
{
    /** Skattereduktioner som hör till en faktura (inte ordern). */
    private function listTaxReductionsForInvoice(string $invoiceNumber, array $invoiceResponse): array
    {
        $invoice = is_array($invoiceResponse['Invoice'] ?? null) ? $invoiceResponse['Invoice'] : $invoiceResponse;
        $listUrl = trim((string) ($invoice['@urlTaxReductionList'] ?? ''));
        if ($listUrl !== '') {
            $path = $this->apiPathFromUrl($listUrl);
            if ($path !== '') {
                $out = [];
                foreach ($this->taxReductionsFromResponse($this->request('GET', $path)) as $row) {
                    if (is_array($row) && strtoupper(trim((string) ($row['ReferenceDocumentType'] ?? 'INVOICE'))) === 'INVOICE') {
                        $out[] = $row;
                    }
                }
                return $out;
            }
        }
        $matched = [];
        $page = 1;
        do {
            $data = $this->request('GET', '/taxreductions?filter=invoices&limit=100&page=' . $page);
            foreach ($this->taxReductionsFromResponse($data) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (trim((string) ($row['ReferenceNumber'] ?? '')) === $invoiceNumber
                    && strtoupper(trim((string) ($row['ReferenceDocumentType'] ?? 'INVOICE'))) === 'INVOICE') {
                    $matched[] = $row;
                }
            }
            $meta = is_array($data['MetaInformation'] ?? null) ? $data['MetaInformation'] : [];
            $totalPages = (int) ($meta['@TotalPages'] ?? $meta['TotalPages'] ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= 20);
        return $matched;
    }

    private static function pnrKey(string $pnr): string
    {
        $digits = preg_replace('/\D+/', '', $pnr) ?? '';
        return strlen($digits) === 12 ? substr($digits, 2) : $digits;
    }

    private static function maskPnr(string $pnr): string
    {
        $pnr = trim($pnr);
        return $pnr !== '' ? substr($pnr, 0, max(0, strlen($pnr) - 4)) . 'XXXX' : '';
    }

    /** Låst faktura: bokförd eller makulerad går inte att ändra. */
    public static function invoiceLocked(array $invoice): bool
    {
        $truthy = static fn ($v): bool => $v === true || $v === 1 || $v === '1' || strtolower((string) $v) === 'true';
        return $truthy($invoice['Booked'] ?? false) || $truthy($invoice['Cancelled'] ?? false);
    }

    /**
     * Fakturans grön teknik (bara läsning). Personnummer maskas.
     *
     * @return array<string,mixed>
     */
    public function invoiceGreenTechReadout(string $invoiceNumber): array
    {
        $live = $this->getInvoice($invoiceNumber);
        $body = is_array($live['Invoice'] ?? null) ? $live['Invoice'] : $live;
        [$hydrated] = $this->hydrateTaxReductions($this->listTaxReductionsForInvoice(trim($invoiceNumber), $live));
        $people = [];
        foreach ($hydrated as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $people[] = [
                'Id' => (string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''),
                'ReferenceDocumentType' => (string) ($taxRow['ReferenceDocumentType'] ?? ''),
                'ReferenceNumber' => (string) ($taxRow['ReferenceNumber'] ?? ''),
                'CustomerName' => (string) ($taxRow['CustomerName'] ?? ''),
                'SocialSecurityNumber' => self::maskPnr((string) ($taxRow['SocialSecurityNumber'] ?? '')),
                'PropertyDesignation' => (string) ($taxRow['PropertyDesignation'] ?? ''),
                'AskedAmount' => self::taxReductionAskedSum($taxRow),
                'TaxReductionAmounts' => self::taxReductionAmountRows($taxRow),
            ];
        }
        return [
            'invoice' => array_intersect_key($body, array_flip([
                'DocumentNumber', 'OrderReference', 'Booked', 'Cancelled', 'Sent', 'FinalPayDate', 'Balance',
                'Total', 'TotalVAT', 'TaxReduction', 'TaxReductionType', 'BasisTaxReduction', 'HouseWork', 'TotalToPay',
                'InvoiceDate', 'VoucherNumber',
            ])),
            'locked' => self::invoiceLocked($body),
            'tax_reductions' => $people,
        ];
    }

    /**
     * Fakturan ska ha samma sökande och belopp som ordern. Fortnox tar inte med
     * medsökande som läggs till på ordern efter att fakturan skapats, och
     * fakturan kan ha skapats med bara huvudsökanden. Ordern är facit.
     * Låst faktura (bokförd/makulerad) ändras aldrig; planen returneras.
     *
     * @return array<string,mixed>
     */
    public function syncInvoiceTaxReductionsFromOrder(string $orderNumber, string $invoiceNumber, bool $apply = true): array
    {
        $orderNumber = trim($orderNumber);
        $invoiceNumber = trim($invoiceNumber);
        $orderLive = $this->getOrder($orderNumber);
        [$orderTax] = $this->hydrateTaxReductions($this->listTaxReductionsForOrder($orderNumber, $orderLive));
        $invLive = $this->getInvoice($invoiceNumber);
        $invBody = is_array($invLive['Invoice'] ?? null) ? $invLive['Invoice'] : $invLive;
        [$invTax] = $this->hydrateTaxReductions($this->listTaxReductionsForInvoice($invoiceNumber, $invLive));
        $locked = self::invoiceLocked($invBody);
        $byPnr = [];
        foreach ($invTax as $taxRow) {
            if (is_array($taxRow)) {
                $byPnr[self::pnrKey((string) ($taxRow['SocialSecurityNumber'] ?? ''))] = $taxRow;
            }
        }
        $lower = [];
        $raise = [];
        $create = [];
        $wanted = [];
        foreach ($orderTax as $src) {
            if (!is_array($src)) {
                continue;
            }
            $pnr = (string) ($src['SocialSecurityNumber'] ?? '');
            $key = self::pnrKey($pnr);
            if ($key === '') {
                continue;
            }
            $amounts = self::positiveTaxAmounts(self::taxReductionAmountRows($src));
            if ($amounts === []) {
                continue;
            }
            $wanted[$key] = true;
            $label = ['name' => (string) ($src['CustomerName'] ?? ''), 'personnummer' => self::maskPnr($pnr), 'amounts' => $amounts];
            if (!isset($byPnr[$key])) {
                $create[] = $label + ['_src' => $src];
                continue;
            }
            $cur = self::taxAmountMap(self::taxReductionAmountRows($byPnr[$key]));
            $tgt = self::taxAmountMap($amounts);
            if ($cur === $tgt) {
                continue;
            }
            $entry = $label + ['_row' => $byPnr[$key], 'from' => $cur];
            if (array_sum($tgt) <= array_sum($cur)) {
                $lower[] = $entry;
            } else {
                $raise[] = $entry;
            }
        }
        $onOrder = [];
        foreach ($orderTax as $src) {
            if (is_array($src)) {
                $onOrder[self::pnrKey((string) ($src['SocialSecurityNumber'] ?? ''))] = true;
            }
        }
        $extra = [];
        $remove = [];
        $removeLabels = [];
        foreach ($byPnr as $key => $taxRow) {
            if (!isset($wanted[$key])) {
                $label = ['name' => (string) ($taxRow['CustomerName'] ?? ''), 'personnummer' => self::maskPnr((string) ($taxRow['SocialSecurityNumber'] ?? ''))];
                $extra[] = $label;
                // Sökande som inte längre finns på ordern (raderad eller ändrad ägare) tas bort från fakturan.
                // Rader utan personnummer, eller vars person finns kvar på ordern (t.ex. 0 kr), lämnas.
                $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
                $ref = trim((string) ($taxRow['ReferenceNumber'] ?? ''));
                if ($key !== '' && !isset($onOrder[$key]) && $id !== '' && ($ref === '' || $ref === $invoiceNumber)) {
                    $remove[] = $id;
                    $removeLabels[] = $label;
                }
            }
        }
        // Bara när ordern har minst en sökande kvar som fakturan ska följa.
        if ($wanted === []) {
            $remove = [];
            $removeLabels = [];
        }
        // Fortnox nekar att ta bort fakturans sista ansökan: blir ingen kvar skapas de nya först.
        $removeFirst = count($byPnr) > count($remove);
        $strip = static function (array $list): array {
            return array_map(static fn (array $e): array => array_diff_key($e, ['_src' => 1, '_row' => 1]), $list);
        };
        $plan = [
            'fortnox_order' => $orderNumber,
            'fortnox_invoice' => $invoiceNumber,
            'locked' => $locked,
            'booked' => (bool) ($invBody['Booked'] ?? false),
            'cancelled' => (bool) ($invBody['Cancelled'] ?? false),
            'create' => $strip($create),
            'update' => $strip(array_merge($lower, $raise)),
            'not_on_order' => $extra,
            'remove' => $removeLabels,
            'in_sync' => $create === [] && $lower === [] && $raise === [] && $remove === [],
            'applied' => false,
        ];
        if ($orderTax === [] || $plan['in_sync'] || $locked || !$apply) {
            return $plan;
        }
        // Ta bort först, sänk sedan, skapa, höj sist: summan per typ får aldrig överskrida möjligt belopp.
        if ($removeFirst) {
            foreach ($remove as $id) {
                $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
            }
        }
        foreach ($lower as $e) {
            $this->putTaxReductionAmounts($e['_row'], $e['amounts']);
        }
        foreach ($create as $e) {
            $src = $e['_src'];
            $this->request('POST', '/taxreductions', [
                'TaxReduction' => [
                    'CustomerName' => (string) ($src['CustomerName'] ?? ''),
                    'SocialSecurityNumber' => (string) ($src['SocialSecurityNumber'] ?? ''),
                    'PropertyDesignation' => (string) ($src['PropertyDesignation'] ?? ''),
                    'ReferenceDocumentType' => 'INVOICE',
                    'ReferenceNumber' => $invoiceNumber,
                    'TaxReductionAmounts' => $e['amounts'],
                ],
            ]);
        }
        if (!$removeFirst) {
            foreach ($remove as $id) {
                $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
            }
        }
        foreach ($raise as $e) {
            $this->putTaxReductionAmounts($e['_row'], $e['amounts']);
        }
        $plan['applied'] = true;
        $plan['after'] = $this->invoiceGreenTechReadout($invoiceNumber);
        return $plan;
    }

    /**
     * Hela fakturan krediteras (PUT /invoices/{n}/credit).
     * Svaret är den nya kreditfakturan, och debetfakturans CreditInvoiceReference
     * pekar på den. Fortnox tillåter en sådan kredit per debetfaktura.
     */
    public function creditInvoice(string $invoiceNumber): array
    {
        $invoiceNumber = trim($invoiceNumber);
        if ($invoiceNumber === '') {
            throw new Exception('Fakturanummer saknas.');
        }
        return $this->request('PUT', '/invoices/' . rawurlencode($invoiceNumber) . '/credit');
    }

    /** Skriver om en faktura. Anropas på kreditfakturan, aldrig på debetfakturan. */
    public function updateInvoice(string $invoiceNumber, array $invoice): array
    {
        $invoiceNumber = trim($invoiceNumber);
        if ($invoiceNumber === '') {
            throw new Exception('Fakturanummer saknas.');
        }
        return $this->request('PUT', '/invoices/' . rawurlencode($invoiceNumber), [
            'Invoice' => $invoice,
        ]);
    }

    public function createInvoice(array $invoice): array
    {
        return $this->request('POST', '/invoices', [
            'Invoice' => $invoice,
        ]);
    }

    /** Nytt utkast. Bokför inte och skickar inte. */
    public function createDraftInvoice(array $invoice): array
    {
        foreach (['Booked', 'Sent', 'Cancelled', 'EmailInformation', 'PrintTemplate', 'EDIInformation', 'WayOfDelivery'] as $drop) {
            unset($invoice[$drop]);
        }
        return $this->createInvoice($invoice);
    }

    /** Makulerar en faktura. Bokför inte och skickar inte. */
    public function cancelInvoice(string $invoiceNumber): array
    {
        $invoiceNumber = trim($invoiceNumber);
        if ($invoiceNumber === '') {
            throw new Exception('Fakturanummer saknas.');
        }
        return $this->request('PUT', '/invoices/' . rawurlencode($invoiceNumber) . '/cancel');
    }

    /**
     * Tar bort skattereduktioner som hör till just denna faktura.
     * Rader vars ReferenceNumber pekar på en annan faktura lämnas kvar.
     *
     * @return list<string> raderade id
     */
    public function deleteInvoiceTaxReductions(string $invoiceNumber): array
    {
        $invoiceNumber = trim($invoiceNumber);
        if ($invoiceNumber === '') {
            return [];
        }
        $invoice = $this->getInvoice($invoiceNumber);
        $deleted = [];
        foreach ($this->listTaxReductionsForInvoice($invoiceNumber, $invoice) as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            $ref = trim((string) ($taxRow['ReferenceNumber'] ?? ''));
            if ($id === '') {
                continue;
            }
            if ($ref !== '' && $ref !== $invoiceNumber) {
                continue;
            }
            $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
            $deleted[] = $id;
        }
        return $deleted;
    }

    public function createInvoiceFromOrder(string $orderNumber): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new Exception('Ordernummer saknas.');
        }
        return $this->request('PUT', '/orders/' . rawurlencode($orderNumber) . '/createinvoice');
    }

    public static function houseWorkHoursFor(string $hw): int
    {
        return self::houseWorkHours($hw);
    }
}
