<?php

/**
 * Hydrering, återställning och justering av skattereduktion.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxSkattereduktionHydrera
{
    /**
     * @param list<array<string,mixed>> $existing
     * @return array{0:list<array<string,mixed>>,1:int}
     */
    private function hydrateTaxReductions(array $existing): array
    {
        $hydrated = [];
        $currentAsked = 0;
        foreach ($existing as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            if ($id !== '') {
                try {
                    $full = $this->request('GET', '/taxreductions/' . rawurlencode($id));
                    if (is_array($full['TaxReduction'] ?? null)) {
                        $taxRow = $full['TaxReduction'];
                    }
                } catch (Throwable) {
                    // Listan får räcka om detaljen inte går att läsa.
                }
            }
            $hydrated[] = $taxRow;
            $currentAsked += self::taxReductionAskedSum($taxRow);
        }
        return [$hydrated, $currentAsked];
    }

    /**
     * @param list<array<string,mixed>> $hydrated
     * @param list<array{name?:string,personnummer?:string}> $owners
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     * @param list<array<string,mixed>> $afterRows
     */
    private function writeAskedSplits(array $hydrated, array $owners, string $fast, string $orderNumber, array $splits, int $people, int $target, array $afterRows): int
    {
        if (
            $hydrated === []
            && self::greenTechHasPositiveAmounts($splits)
            && $afterRows !== []
            && !self::rowsHaveGreenTechHouseWork($afterRows)
        ) {
            throw new Exception('Orderraderna är inte märkta för husarbete, så skattereduktionen kan inte skapas.');
        }
        $people = max(1, $people);
        // Tomma splits + kvarvarande grön-teknik-rader: bygg om från underlaget.
        // Utan underlag (t.ex. tillfälligt nollade priser) behåll befintlig ansökan —
        // aldrig DELETE medan husarbete fortfarande behövs.
        if (!self::greenTechHasPositiveAmounts($splits) && self::rowsHaveGreenTechHouseWork($afterRows)) {
            $rebuilt = self::greenTechRebuildSplitsIfEmpty($afterRows, $splits, $people, $target);
            if (self::greenTechHasPositiveAmounts($rebuilt)) {
                $splits = $rebuilt;
                $target = (int) array_sum(self::greenTechPerTypeFromSplits($rebuilt));
            } elseif ($hydrated !== []) {
                return self::greenTechHydratedAskedSum($hydrated);
            }
        }
        try {
            $this->applyGreenTechSplits($hydrated, $owners, $fast, $orderNumber, $splits);
            return $target;
        } catch (Throwable $e) {
            return $this->recoverAskedSplits($e, $hydrated, $owners, $fast, $orderNumber, $splits, $people, $target, $afterRows);
        }
    }

    /**
     * Fortnox avvisade skrivningen. Nollad typ skrivs tillbaka inom möjligt
     * belopp. Överskridande efter den återställningen försöker igen på taken.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<array{name?:string,personnummer?:string}> $owners
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     * @param list<array<string,mixed>> $afterRows
     */
    private function recoverAskedSplits(Throwable $e, array $hydrated, array $owners, string $fast, string $orderNumber, array $splits, int $people, int $target, array $afterRows): int
    {
        $message = $e->getMessage();
        if (self::isZeroWorkTypeAmount($message) && $hydrated !== []) {
            try {
                $restored = $this->putRestoredZeroedType($message, $hydrated, $splits, $afterRows);
            } catch (Throwable $restoreError) {
                if (self::isPerTypeTaxAmountTooHigh($restoreError->getMessage())) {
                    return $this->retryPerTypeCap($hydrated, $owners, $fast, $orderNumber, $people, $afterRows, true);
                }
                throw $restoreError;
            }
            if ($restored > 0) {
                return $restored;
            }
            throw new Exception(self::zeroWorkTypeUiMessage($message));
        }
        if (self::isTaxReductionMustUpdate($message)) {
            $trySplits = self::greenTechRebuildSplitsIfEmpty($afterRows, $splits, $people, $target);
            if ($this->putRelistedTaxReductions($message, $orderNumber, $trySplits)) {
                if (self::greenTechHasPositiveAmounts($trySplits)) {
                    return (int) array_sum(self::greenTechPerTypeFromSplits($trySplits));
                }
                return $target;
            }
            // Fortnox kräver PUT men relist misslyckades. Ta inte bort ansökan
            // så länge ordern fortfarande har grön-teknik-husarbete.
            if (self::rowsHaveGreenTechHouseWork($afterRows) && $hydrated !== []) {
                return self::greenTechHydratedAskedSum($hydrated);
            }
            throw new Exception(self::taxReductionUpdateUiMessage($afterRows));
        }
        if (self::isPersonCapTaxAmountTooHigh($message)) {
            return $this->retryPerTypeCap($hydrated, $owners, $fast, $orderNumber, $people, $afterRows, false);
        }
        if (self::isPerTypeTaxAmountTooHigh($message)) {
            return $this->retryPerTypeCap($hydrated, $owners, $fast, $orderNumber, $people, $afterRows, false);
        }
        if (!self::isTaxAmountTooHigh($message)) {
            throw $e;
        }
        $shrunk = self::shrinkGreenTechTypes(self::greenTechPerTypeFromSplits($splits), $message, $people);
        $retry = self::greenTechSplitsFromTypes($shrunk, $people);
        try {
            $this->applyGreenTechSplits($hydrated, $owners, $fast, $orderNumber, $retry);
        } catch (Throwable $retryError) {
            $retryMessage = $retryError->getMessage();
            if (self::isPerTypeTaxAmountTooHigh($retryMessage)) {
                return $this->retryPerTypeCap($hydrated, $owners, $fast, $orderNumber, $people, $afterRows, false);
            }
            if (self::isZeroWorkTypeAmount($retryMessage) && $hydrated !== []) {
                return $this->restoreZeroedOrGiveUp($retryMessage, $hydrated, $retry, $afterRows);
            }
            throw $retryError;
        }
        return (int) array_sum($shrunk);
    }

    /**
     * @param list<array<string,mixed>> $hydrated
     * @param list<array{name?:string,personnummer?:string}> $owners
     * @param list<array<string,mixed>> $afterRows
     */
    private function retryPerTypeCap(array $hydrated, array $owners, string $fast, string $orderNumber, int $people, array $afterRows, bool $fromRestore): int
    {
        $bases = self::houseworkBases($afterRows);
        $people = max(1, $people);
        $capTarget = self::greenTechPossible($bases, $people);
        $retry = self::greenTechSplits($bases, $people, $capTarget);
        try {
            $this->applyGreenTechSplits($hydrated, $owners, $fast, $orderNumber, $retry);
            return $capTarget;
        } catch (Throwable $retryError) {
            $retryMessage = $retryError->getMessage();
            if (self::isZeroWorkTypeAmount($retryMessage) && $hydrated !== []) {
                return $this->restoreZeroedOrGiveUp($retryMessage, $hydrated, $retry, $afterRows);
            }
            if ($fromRestore && self::isPerTypeTaxAmountTooHigh($retryMessage)) {
                throw new Exception(self::zeroWorkTypeUiMessage($retryMessage));
            }
            throw $retryError;
        }
    }

    /**
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     * @param list<array<string,mixed>> $afterRows
     */
    private function restoreZeroedOrGiveUp(string $message, array $hydrated, array $splits, array $afterRows): int
    {
        try {
            $restored = $this->putRestoredZeroedType($message, $hydrated, $splits, $afterRows);
        } catch (Throwable $restoreError) {
            if (self::isPerTypeTaxAmountTooHigh($restoreError->getMessage())) {
                throw new Exception(self::zeroWorkTypeUiMessage($message));
            }
            throw $restoreError;
        }
        if ($restored > 0) {
            return $restored;
        }
        throw new Exception(self::zeroWorkTypeUiMessage($message));
    }

    /**
     * @param list<array<string,mixed>> $hydrated
     * @param list<array{name?:string,personnummer?:string}> $owners
     * @param list<list<array<string,mixed>>> $splits
     */
    private function applyGreenTechSplits(array $hydrated, array $owners, string $fast, string $orderNumber, array $splits): void
    {
        if ($hydrated === []) {
            $this->postGreenTechSplits($owners, $fast, $orderNumber, $splits);
            return;
        }
        $write = self::greenTechAmountWrite($hydrated, $splits);
        // En typ som försvinner medan en annan finns kvar ska PUT:as.
        // DELETE nekas så länge ordern har husarbete: «använd PUT för att
        // istället uppdatera». Tomma belopp får aldrig leda till DELETE —
        // skrivaren ska ha byggt om eller behållit ansökan innan den kommer hit.
        if (!empty($write['replace']) && !self::greenTechHasPositiveAmounts($write['amounts'])) {
            throw new Exception('Skattereduktionen kan inte tas bort så länge ordern är märkt för husarbete. Behåll en rad med husarbete.');
        }
        $this->putGreenTechSplits($hydrated, $write['amounts']);
    }

    /** Orderns visade skattereduktion följer summan på ansökningarna. */
    private function projectOrderAsked(array $order, int $asked): array
    {
        if ($asked < 0 || !function_exists('flow_ordrar_fortnox_order_body') || !function_exists('flow_ordrar_fortnox_with_asked')) {
            return $order;
        }
        $body = flow_ordrar_fortnox_order_body($order);
        if (!isset($body['TaxReduction']) || !is_numeric($body['TaxReduction'])) {
            return $order;
        }
        $tax = (int) round((float) $body['TaxReduction']);
        if ($tax === $asked) {
            return $order;
        }
        return flow_ordrar_fortnox_with_asked($order, $tax, $asked);
    }

    /** Om orderns skattereduktion fortfarande är högre än ansökan, följer att betala ansökan. */
    private function alignStaleHighTax(array $order, int $asked): array
    {
        if ($asked < 0 || !function_exists('flow_ordrar_fortnox_order_body') || !function_exists('flow_ordrar_fortnox_with_asked')) {
            return $order;
        }
        $body = flow_ordrar_fortnox_order_body($order);
        if (!isset($body['TaxReduction']) || !is_numeric($body['TaxReduction'])) {
            return $order;
        }
        $tax = (int) round((float) $body['TaxReduction']);
        if ($tax <= $asked) {
            return $order;
        }
        return flow_ordrar_fortnox_with_asked($order, $tax, $asked);
    }
}
