<?php

/**
 * Rensning av skattereduktioner.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxSkattereduktionRensa
{
    /**
     * Ta bort de ansökningar Fortnox inte släpper så länge ordern är märkt
     * för husarbete. Live 7/10:
     *  - DELETE av sista ansökan nekas medan ordern är märkt (22:58, även med
     *    husarbete av på raderna);
     *  - TaxReductionType none nekas medan rader har husarbete (22:47) eller
     *    en grön husarbetstyp (23:03), och en tom typ på raden ignoreras (23:06).
     * Därför PUT med typ none där raderna med grön typ är borttagna en stund
     * (de skrivs tillbaka i nästa PUT, utan gamla RowId). Ett nekat försök
     * ändrar ingenting i Fortnox, så varianterna prövas i tur och ordning.
     *
     * @param list<array<string,mixed>> $beforeRows
     * @param array{unmarked:bool,rows_written:bool,rows_dropped:bool} $state
     */
    private function clearLastTaxReductions(string $orderNumber, array $beforeRows, array &$state): void
    {
        $green = ['STORAGESELFPRODUCEDELECTRICITY', 'SOLARCELLS', 'CHARGINGSTATIONELECTRICVEHICLE'];
        $variants = [
            'gröna rader borttagna' => static fn (string $type): bool => in_array($type, $green, true),
            'alla husarbetsrader borttagna' => static fn (string $type): bool => $type !== '',
        ];
        $errors = [];
        $state['rows_written'] = true;
        $state['unmarked'] = true;
        $state['rows_dropped'] = true;
        $done = false;
        foreach ($variants as $label => $drop) {
            $keep = [];
            foreach (self::cleanOrderRows($beforeRows) as $r) {
                $type = trim((string) ($r['HouseWorkType'] ?? ''));
                if (!empty($r['HouseWork']) || $drop($type)) {
                    continue;
                }
                unset($r['HouseWorkHoursToReport']);
                $keep[] = $r;
            }
            try {
                $this->request('PUT', '/orders/' . rawurlencode($orderNumber), ['Order' => ['TaxReductionType' => 'none', 'OrderRows' => $keep]]);
                $done = true;
                break;
            } catch (Throwable $e) {
                $errors[] = 'typ none, ' . $label . ': ' . $e->getMessage();
            }
        }
        if (!$done) {
            throw new Exception('sista ansökan kan inte tas bort (' . implode(' / ', $errors) . ')');
        }
        try {
            $this->deleteRemainingTaxReductions($orderNumber);
        } catch (Throwable $e) {
            throw new Exception('sista ansökan kan inte tas bort (ta bort med typ none: ' . $e->getMessage() . ')');
        }
    }

    /**
     * Tar bort alla ansökningar på en order (används på en makulerad order som ersätts).
     * Returnerar antal borttagna. Kastar vid fel, anroparen avgör om det är ödesdigert.
     */
    public function deleteOrderTaxReductions(string $orderNumber): int
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return 0;
        }
        $removed = 0;
        foreach ($this->listTaxReductionsForOrder($orderNumber, $this->getOrder($orderNumber)) as $taxRow) {
            if (!is_array($taxRow)) {
                continue;
            }
            // Listan kan komma från orderns @urlTaxReductionList utan filter: radera bara ansökningar som
            // uttryckligen hör till just den här ordern, aldrig någon annans.
            if (trim((string) ($taxRow['ReferenceNumber'] ?? '')) !== $orderNumber) {
                continue;
            }
            $refType = strtoupper(trim((string) ($taxRow['ReferenceDocumentType'] ?? '')));
            if ($refType !== '' && $refType !== 'ORDER') {
                continue;
            }
            $id = trim((string) ($taxRow['Id'] ?? $taxRow['id'] ?? ''));
            if ($id !== '') {
                $this->request('DELETE', '/taxreductions/' . rawurlencode($id));
                $removed++;
            }
        }

        return $removed;
    }

    private function deleteRemainingTaxReductions(string $orderNumber): void
    {
        // Samma filter som deleteOrderTaxReductions: listan kan komma ofiltrerad från orderns
        // @urlTaxReductionList, så bara ansökningar som hör till just den här ordern tas bort.
        $this->deleteOrderTaxReductions($orderNumber);
    }
}
