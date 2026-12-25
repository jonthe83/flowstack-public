<?php

/**
 * Grön teknik: skrivning och omskrivning av rader.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxGronTeknikSkriv
{
    /**
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     */
    private function putGreenTechSplits(array $hydrated, array $splits): int
    {
        $wrote = 0;
        foreach ($hydrated as $i => $taxRow) {
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $amounts = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
            if ($amounts === []) {
                continue;
            }
            $body = ['TaxReductionAmounts' => $amounts];
            $designation = trim((string) ($taxRow['PropertyDesignation'] ?? ''));
            if ($designation !== '') {
                $body['PropertyDesignation'] = $designation;
            }
            $this->request('PUT', '/taxreductions/' . rawurlencode($id), [
                'TaxReduction' => $body,
            ]);
            $wrote++;
        }
        return $wrote;
    }

    /**
     * En försvunnen arbetstyp går inte att nolla. Ansökan tas bort och skrivs
     * om med bara de typer som fortfarande har ett belopp över 0.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array<string,mixed>>> $splits
     */
    private function replaceGreenTechSplits(array $hydrated, string $orderNumber, array $splits): void
    {
        $orderNumber = trim($orderNumber);
        if (!self::greenTechHasPositiveAmounts($splits)) {
            throw new Exception('Skattereduktionen kan inte tas bort så länge ordern är märkt för husarbete. Behåll en rad med husarbete.');
        }
        $templates = [];
        foreach ($hydrated as $i => $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $templates[$i] = $taxRow;
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            try {
                $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
            } catch (Throwable $e) {
                if (!self::isTaxReductionMustUpdate($e->getMessage())) {
                    throw $e;
                }
                if ($this->putRelistedTaxReductions($e->getMessage(), $orderNumber, $splits)) {
                    return;
                }
                throw new Exception('Skattereduktionen kan inte tas bort så länge ordern är märkt för husarbete. Behåll en rad med husarbete.');
            }
        }
        foreach ($templates as $i => $taxRow) {
            $amounts = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
            if ($amounts === []) {
                continue;
            }
            $name = trim((string) ($taxRow['CustomerName'] ?? ''));
            $pnr = trim((string) ($taxRow['SocialSecurityNumber'] ?? ''));
            $designation = trim((string) ($taxRow['PropertyDesignation'] ?? ''));
            if ($name === '' || $pnr === '' || $designation === '' || $orderNumber === '') {
                throw new Exception('Kunde inte skriva om skattereduktionen utan den borttagna arbetstypen.');
            }
            $this->request('POST', '/taxreductions', [
                'TaxReduction' => [
                    'CustomerName' => $name,
                    'SocialSecurityNumber' => $pnr,
                    'PropertyDesignation' => $designation,
                    'ReferenceDocumentType' => 'ORDER',
                    'ReferenceNumber' => $orderNumber,
                    'TaxReductionAmounts' => $amounts,
                ],
            ]);
        }
    }

    /**
     * @param list<array{name?:string,personnummer?:string}> $owners
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     */
    private function postGreenTechSplits(array $owners, string $fastighetsbeteckning, string $orderNumber, array $splits): void
    {
        $fastighetsbeteckning = $this->requirePropertyDesignation($fastighetsbeteckning);
        if (trim($orderNumber) === '') {
            throw new Exception('Ordernummer saknas.');
        }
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
            $eligible[] = ['name' => $name, 'personnummer' => $pnr];
        }
        if ($eligible === []) {
            throw new Exception('Saknas person för skattereduktion.');
        }
        $created = 0;
        foreach ($eligible as $i => $owner) {
            $amounts = self::positiveTaxAmounts(is_array($splits[$i] ?? null) ? $splits[$i] : []);
            if ($amounts === []) {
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
                        'TaxReductionAmounts' => $amounts,
                    ],
                ]);
            } catch (Throwable $e) {
                if ($this->putRelistedTaxReductions($e->getMessage(), $orderNumber, $splits)) {
                    return;
                }
                throw $e;
            }
            $created++;
        }
        if ($created === 0) {
            throw new Exception('Kunde inte skapa skattereduktion med PropertyDesignation.');
        }
    }

    public function addProperty(array $owners, string $fastighetsbeteckning, string $email, string $phone, array $address = []): array
    {
        $first = $owners[0] ?? [];
        $probe = flow_fortnox_test_lead_probe([
            'email' => $email,
            'phone' => $phone,
            'names' => [trim((string) ($first['name'] ?? ''))],
        ]);
        if (!empty($probe['test'])) {
            flow_fortnox_log_test_skip($probe);

            return flow_fortnox_test_order_result();
        }
        $customerNumber = $this->findOrCreateCustomer($first, $email, $phone, $address);
        try {
            $orderNumber = $this->createOrder($customerNumber, $fastighetsbeteckning, (string) ($first['name'] ?? ''), $address);
        } catch (Exception $e) {
            if (!$this->isMissingOrInactiveError($e->getMessage())) {
                throw $e;
            }
            $skip = [$customerNumber => true];
            $next = $this->findOrCreateCustomer($first, $email, $phone, $address, $skip);
            if ($next === '' || $next === $customerNumber) {
                $next = $this->createPrivateCustomer(
                    trim((string) ($first['name'] ?? '')),
                    trim((string) ($first['personnummer'] ?? '')),
                    $email,
                    $phone,
                    $address
                );
            }
            if ($next === '' || $next === $customerNumber) {
                throw $e;
            }
            $customerNumber = $next;
            $orderNumber = $this->createOrder($customerNumber, $fastighetsbeteckning, (string) ($first['name'] ?? ''), $address);
        }
        $tax = $this->writeTaxReductionPropertyDesignation($owners, $fastighetsbeteckning, $orderNumber);
        return [
            'customerNumber' => $customerNumber,
            'orderNumber' => $orderNumber,
            'taxReductions' => $tax['count'],
            'taxReductionError' => $tax['error'],
        ];
    }

    /**
     * Arbetstyper som de nya raderna rymmer men som ansökan saknar helt,
     * till exempel en laddbox som läggs till på en batteriorder.
     *
     * @param list<array<string,mixed>> $afterRows
     * @param array<string,int> $askedByType
     * @return list<string>
     */
    public static function greenTechNewTypes(array $afterRows, array $askedByType): array
    {
        $out = [];
        foreach (self::greenTechPossibleByType(self::houseworkBases($afterRows)) as $type => $cap) {
            if ($cap > 0 && (int) ($askedByType[$type] ?? 0) <= 0) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /**
     * Ny grön teknik-typ på en order som redan har ansökan.
     *
     * Fortnox har två regler som låser varandra:
     * - en ansökan får inte ha en typ som saknar husarbetsrad på ordern
     *   («Ogiltig husarbetestyp. Det finns ingen husarbetesrad …»);
     * - en orderrad med husarbete får inte sparas medan ansökan finns och
     *   typens summa är 0 («Den totala ansökta summan för en typ får inte vara 0»).
     * Fortnox har inget anrop som skriver rader och belopp samtidigt. Samma väg
     * som en ny order därför: ta bort ansökningarna, skriv raderna, skapa
     * ansökningarna igen med hela beloppet per person och typ. Nekar Fortnox
     * att ta bort den sista ansökan («använd PUT») tas markeringen för
     * skattereduktion av ordern först och sätts tillbaka med raderna.
     * Går något fel återställs raderna och de gamla ansökningarna.
     *
     * Ingenting görs (applies=false) om ordern saknar ansökan eller om
     * raderna varken lägger till eller tar bort en arbetstyp.
     *
     * @param list<array<string,mixed>> $afterRows
     * @param list<array<string,mixed>> $owners
     * @param array<string,mixed> $orderFields övriga orderfält i samma PUT som raderna
     * @return array{applies:bool,order?:array<string,mixed>,asked?:int,types?:list<string>,splits?:list<list<array{WorkType:string,AskedAmount:int}>>}
     */
    public function rewriteRowsWithNewGreenTechTypes(string $orderNumber, array $afterRows, array $owners = [], array $orderFields = [], string $fallbackDesignation = ''): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '' || !self::rowsHaveGreenTechHouseWork($afterRows)) {
            return ['applies' => false];
        }
        $live = $this->getOrder($orderNumber);
        $liveBody = is_array($live['Order'] ?? null) ? $live['Order'] : $live;
        $existing = $this->listTaxReductionsForOrder($orderNumber, $live);
        [$hydrated] = $this->hydrateTaxReductions($existing);
        $hydrated = array_values(array_filter($hydrated, static function ($row): bool {
            return is_array($row) && trim((string) ($row['Id'] ?? $row['id'] ?? '')) !== '';
        }));
        $beforeRows = is_array($liveBody['OrderRows'] ?? null) ? array_values(array_filter($liveBody['OrderRows'], 'is_array')) : [];
        $liveIds = [];
        foreach ($beforeRows as $r) {
            $liveIds[(string) ($r['RowId'] ?? '')] = true;
        }
        if ($hydrated === []) {
            // Ordern saknar ansökan. Märkt för grön teknik med husarbetsrader:
            // den vanliga vägen. Annars (typ none eller inga husarbetsrader,
            // t.ex. efter ett avbrutet försök) skrivs den som en ny order:
            // rader + green, sedan en ansökan per ägare.
            $liveType = strtolower(trim((string) ($liveBody['TaxReductionType'] ?? '')));
            if (($liveType === 'green' && self::rowsHaveGreenTechHouseWork($beforeRows)) || $owners === []) {
                return ['applies' => false];
            }
            return $this->writeGreenTechAsNew($orderNumber, $afterRows, $beforeRows, $liveBody, $owners, $orderFields, $fallbackDesignation, $liveIds);
        }
        $askedByType = self::greenTechAskedByType($hydrated);
        $types = self::greenTechNewTypes($afterRows, $askedByType);
        $removed = self::greenTechLingeringTypes($hydrated, $afterRows);
        if ($types === [] && $removed === []) {
            return ['applies' => false];
        }
        // En typ som försvinner låser Fortnox på samma sätt som en ny typ:
        // raderna får inte sparas medan ansökan nämner den, och ansökan får
        // inte nollas medan den gamla raden finns kvar.
        if ($types === []) {
            $types = $removed;
        }

        // Ögonblicksbild av ansökningarna. Utan namn och personnummer går de
        // inte att skapa igen, och då rörs ingenting.
        $snapshot = [];
        $designation = '';
        foreach ($hydrated as $taxRow) {
            $name = trim((string) ($taxRow['CustomerName'] ?? ''));
            $pnr = trim((string) ($taxRow['SocialSecurityNumber'] ?? ''));
            $fast = trim((string) ($taxRow['PropertyDesignation'] ?? ''));
            if ($name === '' || $pnr === '') {
                throw new Exception(self::newTypeUiMessage('ansökan saknar namn eller personnummer och kan inte skrivas om', $types) );
            }
            if ($designation === '' && $fast !== '') {
                $designation = $fast;
            }
            $snapshot[] = [
                'id' => trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? '')),
                'name' => $name,
                'personnummer' => $pnr,
                'designation' => $fast,
                'key' => self::ownerSeenKey($name, $pnr),
                'amounts' => self::taxReductionAmountRows($taxRow),
            ];
        }
        if ($designation === '') {
            $designation = trim((string) ($liveBody['Comments'] ?? ''));
        }
        if ($designation === '') {
            $designation = trim($fallbackDesignation);
        }
        if ($designation === '') {
            throw new Exception(self::newTypeUiMessage('fastighetsbeteckning saknas på ansökan', $types));
        }
        $applicants = [];
        $seen = [];
        foreach ($snapshot as $person) {
            $seen[$person['key']] = true;
            $applicants[] = $person;
        }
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
            $applicants[] = ['name' => $name, 'personnummer' => $pnr, 'designation' => $designation, 'key' => $key, 'amounts' => []];
        }
        $people = max(1, count($applicants));
        $bases = self::houseworkBases($afterRows);
        $splits = self::greenTechSplits($bases, $people, self::greenTechPossible($bases, $people));

        $state = ['unmarked' => false, 'rows_written' => false, 'rows_dropped' => false];
        try {
            $survivors = [];
            foreach ($snapshot as $i => $person) {
                if ($survivors !== []) {
                    $survivors[] = $person;
                    continue;
                }
                try {
                    $this->request('DELETE', '/taxreductions/' . rawurlencode($person['id']));
                } catch (Throwable $e) {
                    if (!self::isTaxReductionMustUpdate($e->getMessage())) {
                        throw $e;
                    }
                    $survivors[] = $person;
                }
            }
            if ($survivors !== []) {
                // Den sista ansökan går inte att ta bort så länge ordern är
                // märkt för husarbete (live 7/10 22:58, även med husarbete av
                // på raderna), och TaxReductionType none nekas medan rader har
                // husarbete (live 22:47). Därför: rader med husarbete av,
                // sedan typ none i samma PUT, sedan bort med det som är kvar.
                $this->clearLastTaxReductions($orderNumber, $beforeRows, $state);
            }
            $body = $orderFields;
            unset($body['OrderRows']);
            $body['OrderRows'] = self::cleanOrderRows($afterRows, $state['rows_dropped'], $liveIds);
            if ($state['unmarked']) {
                $body['TaxReductionType'] = 'green';
            }
            $state['rows_written'] = true;
            $this->request('PUT', '/orders/' . rawurlencode($orderNumber), ['Order' => $body]);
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
                        'PropertyDesignation' => $person['designation'] !== '' ? $person['designation'] : $designation,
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
            $restoreError = $this->restoreGreenTechRewrite($orderNumber, $beforeRows, $snapshot, $state);
            appLog('fortnox_gt_new_type_failed', [
                'account' => $this->account,
                'orderNumber' => $orderNumber,
                'types' => $types,
                'error' => $e->getMessage(),
                'restoreError' => $restoreError,
            ]);
            throw new Exception(self::newTypeUiMessage($e->getMessage(), $types, $restoreError));
        }
        return [
            'applies' => true,
            'order' => $this->getOrder($orderNumber),
            'asked' => (int) array_sum(self::greenTechPerTypeFromSplits($splits)),
            'types' => $types,
            'splits' => $splits,
        ];
    }
}
