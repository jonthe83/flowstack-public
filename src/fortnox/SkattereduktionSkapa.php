<?php

/**
 * Skapa, synka och sänka skattereduktion.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxSkattereduktionSkapa
{
    public function createTaxReductions(array $owners, string $fastighetsbeteckning, string $orderNumber, array $prices, ?int $splitAmong = null, string $documentType = 'ORDER'): int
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
            $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            $digits = preg_replace('/\D+/', '', $pnr) ?? '';
            if (strlen($digits) === 12) {
                $digits = substr($digits, 2);
            }
            $key = $digits . '|' . $fold;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $eligible[] = ['name' => $name, 'personnummer' => $pnr];
        }
        if ($eligible === []) {
            throw new Exception('Saknas person för skattereduktion.');
        }
        $n = $splitAmong !== null && $splitAmong > 0 ? $splitAmong : count($eligible);
        $n = max(1, $n);
        $perType = self::greenTechClampToPeopleCap(self::greenTechPossibleByType($prices), $n);
        $splits = self::greenTechSplitsFromTypes($perType, $n);
        $created = 0;
        foreach ($eligible as $index => $owner) {
            $amounts = is_array($splits[$index] ?? null) ? $splits[$index] : [];
            if ($amounts === []) {
                continue;
            }
            try {
                $this->request('POST', '/taxreductions', [
                    'TaxReduction' => [
                        // TypeOfReduction omitted (live): Fortnox rejects GREEN here.
                        'CustomerName' => $owner['name'],
                        'SocialSecurityNumber' => $owner['personnummer'],
                        'PropertyDesignation' => $fastighetsbeteckning,
                        'ReferenceDocumentType' => $documentType === 'INVOICE' ? 'INVOICE' : 'ORDER',
                        'ReferenceNumber' => $orderNumber,
                        'TaxReductionAmounts' => $amounts,
                    ],
                ]);
            } catch (Throwable $e) {
                $pad = [];
                for ($padAt = 0; $padAt < $created; $padAt++) {
                    $pad[] = [];
                }
                $pad[] = $amounts;
                if (!$this->putRelistedTaxReductions($e->getMessage(), $orderNumber, $pad)) {
                    if (self::isTaxReductionMustUpdate($e->getMessage())) {
                        throw new Exception('Orderraderna är inte märkta för husarbete, så skattereduktionen kan inte skapas.');
                    }
                    throw $e;
                }
            }
            $created++;
        }
        if ($created === 0) {
            throw new Exception('Kunde inte skapa skattereduktion med PropertyDesignation.');
        }
        return $created;
    }

    /**
     * När orderrader redan är skrivna: höj ansökan till möjlig skattereduktion,
     * om användaren inte själv har begränsat beloppet. Sänkning som måste ske
     * före radskrivningen görs i lowerKopTaxReduction.
     *
     * @param list<array<string,mixed>> $beforeRows
     * @param list<array<string,mixed>> $afterRows
     * @param array<string,mixed> $order
     * @return array{order:array<string,mixed>,capped?:bool,asked?:int,mojlig?:int,error?:string,update?:bool}
     */
    public function syncKopTaxReduction(array $row, array $beforeRows, array $afterRows, array $order): array
    {
        $orderNumber = trim((string) ($row['fortnox_order'] ?? ''));
        if ($orderNumber === '') {
            return ['order' => $order, 'update' => false];
        }
        $explicit = !empty($row['fortnox_gt_capped']);
        $storedAsked = (int) ($row['fortnox_gt_asked'] ?? 0);
        try {
            $live = $this->getOrder($orderNumber);
        } catch (Throwable $e) {
            return ['order' => $order, 'error' => $e->getMessage(), 'update' => false];
        }
        $liveRows = function_exists('flow_ordrar_fortnox_order_rows')
            ? flow_ordrar_fortnox_order_rows($live)
            : [];
        if ($liveRows !== []) {
            $afterRows = $liveRows;
            $order = $live;
        }
        try {
            $existing = $this->listTaxReductionsForOrder($orderNumber, $live);
        } catch (Throwable $e) {
            return ['order' => $order, 'error' => $e->getMessage(), 'update' => false];
        }
        [$hydrated, $currentAsked] = $this->hydrateTaxReductions($existing);
        $owners = [];
        if (function_exists('flow_ordrar_fortnox_owners')) {
            try {
                $owners = flow_ordrar_fortnox_owners($row);
            } catch (Throwable) {
                $owners = [];
            }
        }
        $ownerKeys = [];
        foreach ($owners as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $name = trim((string) ($owner['name'] ?? ''));
            $pnr = trim((string) ($owner['personnummer'] ?? ''));
            if ($name === '' || $pnr === '') {
                continue;
            }
            $ownerKeys[self::ownerSeenKey($name, $pnr)] = true;
        }
        $coveredKeys = [];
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
            if (isset($ownerKeys[$key])) {
                $coveredKeys[$key] = true;
            }
        }
        $missingOwner = false;
        foreach ($ownerKeys as $key => $_present) {
            if (!isset($coveredKeys[$key])) {
                $missingOwner = true;
                break;
            }
        }
        if ($hydrated !== [] && $missingOwner) {
            $fast = trim((string) ($row['fastighetsbeteckning'] ?? ''));
            if ($fast === '') {
                $first = $hydrated[0] ?? [];
                $fast = is_array($first) ? trim((string) ($first['PropertyDesignation'] ?? '')) : '';
            }
            if ($fast !== '') {
                $attached = $this->writeTaxReductionPropertyDesignation($owners, $fast, $orderNumber, true);
                if (trim((string) ($attached['error'] ?? '')) !== '') {
                    return ['order' => $order, 'error' => (string) $attached['error'], 'update' => false];
                }
                try {
                    $existing = $this->listTaxReductionsForOrder($orderNumber, $live);
                    [$hydrated, $currentAsked] = $this->hydrateTaxReductions($existing);
                } catch (Throwable $e) {
                    return ['order' => $order, 'error' => $e->getMessage(), 'update' => false];
                }
                $order = $this->projectOrderAsked($order, $currentAsked);
            }
        }
        // Ägare som tagits bort på ordern (raderade eller ändrade) får ingen ansökan kvar i Fortnox.
        // Annars följer de med till fakturan när den skapas från ordern. Kräver en komplett ägarlista
        // (alla med personnummer) och lämnar alltid minst en ansökan kvar (Fortnox nekar sista).
        $removedOwners = 0;
        $askedBeforeRemoval = $currentAsked;
        if ($ownerKeys !== [] && count($ownerKeys) === count($owners)) {
            $keepPnr = [];
            foreach (array_keys($ownerKeys) as $key) {
                $keepPnr[explode('|', (string) $key, 2)[0]] = true;
            }
            $stale = [];
            $kept = 0;
            // Detaljraderna (hydrerade) bär personnummer; listraderna gör det oftast inte.
            foreach ($hydrated as $taxRow) {
                if (!is_array($taxRow)) {
                    continue;
                }
                $digits = preg_replace('/\D+/', '', (string) ($taxRow['SocialSecurityNumber'] ?? '')) ?? '';
                if (strlen($digits) === 12) {
                    $digits = substr($digits, 2);
                }
                $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
                $ref = trim((string) ($taxRow['ReferenceNumber'] ?? ''));
                $refType = strtoupper(trim((string) ($taxRow['ReferenceDocumentType'] ?? '')));
                $own = $ref === $orderNumber && ($refType === '' || $refType === 'ORDER');
                if ($id !== '' && $own && $digits !== '' && !isset($keepPnr[$digits])) {
                    $stale[] = $id;
                } elseif ($own) {
                    $kept++;
                }
            }
            if ($stale !== [] && $kept > 0) {
                try {
                    foreach ($stale as $id) {
                        $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
                        $removedOwners++;
                    }
                    $existing = $this->listTaxReductionsForOrder($orderNumber, $live);
                    [$hydrated, $currentAsked] = $this->hydrateTaxReductions($existing);
                } catch (Throwable $e) {
                    return ['order' => $order, 'error' => 'Borttagen ägare kunde inte tas bort i Fortnox (' . $removedOwners . ' av ' . count($stale) . ' borttagna): ' . $e->getMessage(), 'update' => false];
                }
                $order = $this->projectOrderAsked($order, $currentAsked);
            }
        }
        $people = $removedOwners > 0 ? max(count($ownerKeys), 1) : max(count($hydrated), count($ownerKeys), 1);
        $plan = flow_ordrar_gt_sync_plan(
            $beforeRows,
            $afterRows,
            $currentAsked,
            $people,
            $hydrated !== [],
            $explicit,
            $storedAsked,
            function_exists('flow_ordrar_gt_follows_kalkyl') && flow_ordrar_gt_follows_kalkyl($row, $afterRows)
        );
        if ($hydrated !== []) {
            $filled = self::greenTechFillMissingTypes(
                self::houseworkBases($afterRows),
                self::greenTechAskedByType($hydrated),
                $people
            );
            if ($filled !== null && (empty($plan['update']) || !empty($plan['capped']))) {
                $plan['update'] = true;
                $plan['capped'] = false;
                $plan['asked'] = (int) array_sum($filled);
                $plan['splits'] = self::greenTechSplitsFromTypes($filled, $people);
            }
        }
        if ($removedOwners > 0 && $hydrated !== []) {
            // Kvarvarande ägare tar över de borttagnas andel (inom möjligt belopp).
            $target = !empty($plan['capped'])
                ? min($askedBeforeRemoval, (int) ($plan['mojlig'] ?? $askedBeforeRemoval))
                : (int) ($plan['asked'] ?? $askedBeforeRemoval);
            $plan['update'] = true;
            $plan['asked'] = $target;
            $plan['splits'] = self::greenTechSplits(self::houseworkBases($afterRows), $people, $target);
        }
        $lingering = self::greenTechLingeringTypes($hydrated, $afterRows);
        if ($lingering !== [] && empty($plan['update'])) {
            $plan['update'] = true;
            if (!empty($plan['capped'])) {
                $askedByType = self::greenTechAskedByType($hydrated);
                $lingeringSum = 0;
                foreach ($lingering as $type) {
                    $lingeringSum += (int) ($askedByType[$type] ?? 0);
                }
                $trimmed = max(0, (int) ($plan['asked'] ?? 0) - $lingeringSum);
                $plan['asked'] = $trimmed;
                $plan['splits'] = self::greenTechSplits(self::houseworkBases($afterRows), $people, $trimmed);
            }
        }
        if (empty($plan['update'])) {
            $order = $this->alignStaleHighTax($order, $currentAsked);
            return [
                'order' => $order,
                'capped' => !empty($plan['capped']),
                'asked' => (int) ($plan['asked'] ?? $currentAsked),
                'mojlig' => (int) ($plan['mojlig'] ?? 0),
                'update' => false,
            ];
        }
        $splits = is_array($plan['splits'] ?? null) ? $plan['splits'] : [];
        $target = (int) ($plan['asked'] ?? 0);
        $fast = trim((string) ($row['fastighetsbeteckning'] ?? ''));
        try {
            $target = $this->writeAskedSplits($hydrated, $owners, $fast, $orderNumber, $splits, $people, $target, $afterRows);
        } catch (Throwable $e) {
            return ['order' => $order, 'error' => $e->getMessage(), 'update' => false, 'capped' => !empty($plan['capped'])];
        }
        try {
            $refreshed = $this->getOrder($orderNumber);
        } catch (Throwable) {
            $refreshed = $order;
        }
        if (function_exists('flow_ordrar_fortnox_with_asked')) {
            $refreshed = flow_ordrar_fortnox_with_asked($refreshed, $currentAsked, $target);
        }
        return [
            'order' => $refreshed,
            'capped' => !empty($plan['capped']),
            'asked' => $target,
            'mojlig' => (int) ($plan['mojlig'] ?? 0),
            'update' => true,
        ];
    }

    /**
     * Sänk ansökan innan orderraderna skrivs. Varje arbetstyp får bara gå ner
     * till det belopp som både de gamla och de nya raderna rymmer. En typ som
     * ska höjas, till exempel solceller när batteriet samtidigt blir billigare,
     * lämnas tills raderna är sparade. Fortnox jämför annars den högre
     * ansökan med det gamla underlaget och avvisar med «överskrider möjligt
     * belopp för den typen».
     * Live-orderns rader används inte: de är fortfarande de gamla.
     *
     * @param list<array<string,mixed>> $beforeRows
     * @param list<array<string,mixed>> $afterRows
     * @param array<string,mixed> $order
     * @return array{order:array<string,mixed>,capped?:bool,asked?:int,mojlig?:int,error?:string,update?:bool}
     */
    public function lowerKopTaxReduction(array $row, array $beforeRows, array $afterRows, array $order): array
    {
        $orderNumber = trim((string) ($row['fortnox_order'] ?? ''));
        if ($orderNumber === '') {
            return ['order' => $order, 'update' => false];
        }
        $explicit = !empty($row['fortnox_gt_capped']);
        $storedAsked = (int) ($row['fortnox_gt_asked'] ?? 0);
        try {
            $existing = $this->listTaxReductionsForOrder($orderNumber, $order);
        } catch (Throwable) {
            return ['order' => $order, 'update' => false];
        }
        [$hydrated, $currentAsked] = $this->hydrateTaxReductions($existing);
        if ($hydrated === []) {
            return ['order' => $order, 'update' => false, 'asked' => $currentAsked];
        }
        $people = count($hydrated);
        $plan = flow_ordrar_gt_sync_plan(
            $beforeRows,
            $afterRows,
            $currentAsked,
            $people,
            true,
            $explicit,
            $storedAsked,
            function_exists('flow_ordrar_gt_follows_kalkyl') && flow_ordrar_gt_follows_kalkyl($row, $afterRows)
        );
        $hold = self::greenTechHoldBeforeRows(
            self::houseworkBases($beforeRows),
            self::houseworkBases($afterRows),
            self::greenTechAskedByType($hydrated),
            $people
        );
        if (empty($hold['update'])) {
            return [
                'order' => $order,
                'capped' => !empty($plan['capped']),
                'asked' => $currentAsked,
                'mojlig' => (int) ($plan['mojlig'] ?? 0),
                'update' => false,
            ];
        }
        $splits = self::greenTechSplitsFromTypes($hold['per_type'], $people);
        $target = (int) $hold['asked'];
        try {
            $target = $this->writeAskedSplits($hydrated, [], '', $orderNumber, $splits, $people, $target, $afterRows);
        } catch (Throwable $e) {
            return [
                'order' => $order,
                'error' => $e->getMessage(),
                'update' => false,
                'capped' => !empty($plan['capped']),
            ];
        }
        if (function_exists('flow_ordrar_fortnox_with_asked')) {
            $order = flow_ordrar_fortnox_with_asked($order, $currentAsked, $target);
        }
        return [
            'order' => $order,
            'capped' => !empty($plan['capped']),
            'asked' => $target,
            'mojlig' => (int) ($plan['mojlig'] ?? 0),
            'update' => true,
        ];
    }
}
