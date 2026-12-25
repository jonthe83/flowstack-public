<?php

/**
 * Felmeddelanden och återställning vid för högt belopp.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxSkattereduktionFel
{
    /**
     * Fortnox säger både «överstiger» och «överskrider» när ansökan är för hög.
     * Nollad arbetstyp är ett annat fel och ska inte försöka igen med ett lägre belopp.
     */
    public static function isTaxAmountTooHigh(string $message): bool
    {
        if (self::isZeroWorkTypeAmount($message) || self::isTaxReductionMustUpdate($message)) {
            return false;
        }
        if (self::isPersonCapTaxAmountTooHigh($message)) {
            return true;
        }
        if (preg_match('/skattereduktion|tax.?reduction|ansökta summan|asked amount|möjlig(?:t)? belopp|possible amount/iu', $message) !== 1) {
            return false;
        }
        return preg_match('/för högt|for hogt|exceed|överskrider|överskrid|överstiger|too high/iu', $message) === 1;
    }

    /**
     * Fortnox: «Angivet belopp gör att totalen överskrider 50000 kr.»
     * Taket per person och år, inte per arbetstyp.
     */
    public static function isPersonCapTaxAmountTooHigh(string $message): bool
    {
        if (self::isZeroWorkTypeAmount($message) || self::isTaxReductionMustUpdate($message)) {
            return false;
        }
        if (preg_match('/överskrider|överskrida|överstiger|exceed|too high/iu', $message) !== 1) {
            return false;
        }
        if (preg_match('/50\s*000|50000/u', $message) === 1) {
            return true;
        }
        return preg_match('/totalen\s+överskrider|överskrider\s+(?:att\s+)?totalen/iu', $message) === 1;
    }

    /**
     * Fortnox: «Den ansökta summan för en typ får inte överskrida möjligt belopp
     * för den typen (Solceller)». Det är taket per arbetstyp, inte fakturans totalsumma
     * och inte person-taket på 50 000 kr.
     */
    public static function isPerTypeTaxAmountTooHigh(string $message): bool
    {
        if (self::isZeroWorkTypeAmount($message) || self::isTaxReductionMustUpdate($message)) {
            return false;
        }
        if (self::isPersonCapTaxAmountTooHigh($message)) {
            return false;
        }
        if (preg_match('/överskrida|överskrider/iu', $message) !== 1) {
            return false;
        }
        return preg_match('/typ|solceller|belopp/iu', $message) === 1;
    }

    /**
     * Finns minst ett belopp kvar att skriva. Då ska ansökan uppdateras,
     * inte tas bort.
     *
     * @param list<list<array<string,mixed>>> $amounts
     */
    public static function greenTechHasPositiveAmounts(array $amounts): bool
    {
        foreach ($amounts as $person) {
            if (is_array($person) && $person !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Summan av AskedAmount på hydrerade ansökningar.
     *
     * @param list<array<string,mixed>> $hydrated
     */
    public static function greenTechHydratedAskedSum(array $hydrated): int
    {
        $sum = 0;
        foreach ($hydrated as $row) {
            if (is_array($row)) {
                $sum += self::taxReductionAskedSum($row);
            }
        }
        return $sum;
    }

    /**
     * Bygg positiva splits från raderna när planen råkat bli tom
     * men husarbete för grön teknik fortfarande finns.
     *
     * @param list<array<string,mixed>> $afterRows
     * @param list<list<array{WorkType:string,AskedAmount:int}>> $splits
     * @return list<list<array{WorkType:string,AskedAmount:int}>>
     */
    public static function greenTechRebuildSplitsIfEmpty(array $afterRows, array $splits, int $people, int $target): array
    {
        if (self::greenTechHasPositiveAmounts($splits)) {
            return $splits;
        }
        if (!self::rowsHaveGreenTechHouseWork($afterRows)) {
            return $splits;
        }
        $people = max(1, $people);
        $bases = self::houseworkBases($afterRows);
        $possible = self::greenTechPossible($bases, $people);
        if ($possible <= 0) {
            return $splits;
        }
        $want = $target > 0 ? min($target, $possible) : $possible;
        return self::greenTechSplits($bases, $people, $want);
    }

    /**
     * Fortnox: «Minst en skattereduktion måste vara kopplat till en faktura
     * som är märkt för husarbete, använd PUT för att isället uppdatera.»
     * Live-texten skriver «isället». «istället» och «use PUT» räknas också.
     */
    public static function isTaxReductionMustUpdate(string $message): bool
    {
        return preg_match('/använd\s+PUT|anvand\s+PUT|use\s+PUT/iu', $message) === 1;
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    public static function rowsHaveGreenTechHouseWork(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!is_array($row) || self::houseworkRowSkipped($row)) {
                continue;
            }
            if (isset(self::greenTechRates()[(string) ($row['HouseWorkType'] ?? '')])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    private static function taxReductionUpdateUiMessage(array $rows): string
    {
        if ($rows !== [] && !self::rowsHaveGreenTechHouseWork($rows)) {
            return 'Orderraderna är inte märkta för husarbete, så skattereduktionen kan inte skapas.';
        }
        return 'Skattereduktionen kan inte tas bort så länge ordern är märkt för husarbete. Behåll en rad med husarbete.';
    }

    /**
     * Fortnox bad om PUT. Läs om ansökningarna för ordern och skriv beloppen där.
     *
     * @param list<list<array<string,mixed>>> $splits
     */
    private function putRelistedTaxReductions(string $message, string $orderNumber, array $splits): bool
    {
        if (!self::isTaxReductionMustUpdate($message) || !self::greenTechHasPositiveAmounts($splits)) {
            return false;
        }
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return false;
        }
        $order = $this->getOrder($orderNumber);
        $existing = $this->listTaxReductionsForOrder($orderNumber, $order);
        [$hydrated] = $this->hydrateTaxReductions($existing);
        $hydrated = array_values(array_filter($hydrated, static function ($row): bool {
            return is_array($row) && trim((string) ($row['Id'] ?? $row['id'] ?? '')) !== '';
        }));
        if ($hydrated === []) {
            return false;
        }
        try {
            return $this->putGreenTechSplits($hydrated, $splits) > 0;
        } catch (Throwable $e) {
            if (self::isTaxReductionMustUpdate($e->getMessage())) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Fortnox: «Den totala ansökta summan för en typ får inte vara 0 (Lagring …)».
     * Typen finns kvar på ansökan och får inte utelämnas.
     */
    public static function zeroWorkTypeUiMessage(string $message): string
    {
        $named = '';
        if (preg_match('/\(([^)]+)\)/u', $message, $match) === 1) {
            $named = trim((string) $match[1]);
        }
        if ($named !== '') {
            return 'Skattereduktionen för ' . $named . ' kan inte nollställas så länge ordern är märkt för husarbete. Behåll den raden.';
        }
        return 'Skattereduktionen kan inte nollställas så länge ordern är märkt för husarbete. Behåll raden med husarbete.';
    }

    /** @return array<string,string> */
    public static function greenTechTypeLabels(): array
    {
        return [
            'CHARGINGSTATIONELECTRICVEHICLE' => 'Laddningspunkt elfordon',
            'SOLARCELLS' => 'Solceller',
            'STORAGESELFPRODUCEDELECTRICITY' => 'Lagring egenproducerad el',
        ];
    }

    /**
     * Felet när en ny arbetstyp inte gick att lägga till.
     *
     * @param list<string> $types
     */
    public static function newTypeUiMessage(string $message, array $types, string $restoreError = ''): string
    {
        $labels = self::greenTechTypeLabels();
        $names = [];
        foreach ($types as $type) {
            $names[] = $labels[$type] ?? $type;
        }
        $message = rtrim(trim($message), '. ');
        $out = 'Fortnox tog inte emot ' . implode(' och ', $names) . ' på ordern'
            . ($message !== '' ? ': ' . $message : '') . '.';
        if (trim($restoreError) === '') {
            return $out . ' Raderna och skattereduktionen är återställda som innan.';
        }
        return $out . ' Återställningen gick inte hela vägen (' . trim($restoreError) . '). Kontrollera ordern i Fortnox.';
    }

    /**
     * Belopp att skriva tillbaka när Fortnox vägrar nolla en arbetstyp.
     * Högst möjligt belopp på raderna. Utan underlag parkeras en krona per person.
     *
     * @param array<string,int> $askedByType
     * @param array<string,float> $bases
     */
    public static function greenTechRestoreKept(string $type, array $askedByType, array $bases, int $people): int
    {
        if (!isset(self::greenTechRates()[$type])) {
            return 0;
        }
        $previous = max(0, (int) ($askedByType[$type] ?? 0));
        if ($previous <= 0) {
            return 0;
        }
        $people = max(1, $people);
        $cap = (int) (self::greenTechPossibleByType($bases)[$type] ?? 0);
        if ($cap <= 0) {
            return min($people, $previous);
        }
        return min($previous, $cap);
    }

    /**
     * PUT som utelämnade en typ fick «får inte vara 0». Skriv typen igen,
     * högst till möjligt belopp på raderna. Utan underlag parkeras en krona
     * per person. Ingen DELETE.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array<string,mixed>>> $splits
     * @param list<array<string,mixed>> $rows
     */
    private function putRestoredZeroedType(string $message, array $hydrated, array $splits, array $rows): int
    {
        $type = self::workTypeFromTooHighMessage($message);
        if ($type === null || !isset(self::greenTechRates()[$type])) {
            return 0;
        }
        $people = max(1, count($hydrated), count($splits));
        $bases = self::houseworkBases($rows);
        $keep = self::greenTechRestoreKept($type, self::greenTechAskedByType($hydrated), $bases, $people);
        if ($keep <= 0) {
            return 0;
        }
        $per = self::greenTechPerTypeFromSplits($splits);
        $possible = (int) (self::greenTechPossibleByType($bases)[$type] ?? 0);
        if ($possible <= 0) {
            $without = $per;
            unset($without[$type]);
            $released = self::greenTechReleaseForPark($without, $keep);
            if ($released !== null) {
                $per = $released;
            }
        }
        $per[$type] = $keep;
        try {
            $wrote = $this->putGreenTechSplits($hydrated, self::greenTechSplitsFromTypes($per, $people));
        } catch (Throwable $e) {
            if (self::isZeroWorkTypeAmount($e->getMessage()) || self::isTaxReductionMustUpdate($e->getMessage())) {
                return 0;
            }
            throw $e;
        }
        return $wrote > 0 ? (int) array_sum($per) : 0;
    }

    /** Fortnox: «Den totala ansökta summan för en typ får inte vara 0». */
    private static function isZeroWorkTypeAmount(string $message): bool
    {
        return preg_match('/får inte vara 0|far inte vara 0|must not be 0|cannot be 0/iu', $message) === 1;
    }
}
