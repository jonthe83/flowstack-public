<?php

/**
 * Grön teknik: tak, baser och fördelning.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxGronTeknikBelopp
{
    /** Grön teknik-satser. Samma tabell som när ansökan skapas. */
    public static function greenTechRates(): array
    {
        return [
            'CHARGINGSTATIONELECTRICVEHICLE' => 0.50,
            'SOLARCELLS' => 0.15,
            'STORAGESELFPRODUCEDELECTRICITY' => 0.50,
        ];
    }

    /**
     * Skatteverkets tak för grön teknik per person och år.
     * Samma siffra som Offert ($gtCap = sökande × taket).
     */
    public static function greenTechPersonCap(): int
    {
        return 50000;
    }

    /** Totalt tak för ansökan: personer × taket per person. */
    public static function greenTechPeopleCap(int $people): int
    {
        return max(1, $people) * self::greenTechPersonCap();
    }

    /**
     * Klampa belopp per arbetstyp så summan inte går över person-taket.
     * Skär från slutet av satstabellen (lagring → sol → laddbox), samma
     * ordning som när greenTechSplits sänker ett för högt mål.
     *
     * @param array<string,int> $perType
     * @return array<string,int>
     */
    public static function greenTechClampToPeopleCap(array $perType, int $people): array
    {
        $cap = self::greenTechPeopleCap($people);
        $ordered = [];
        foreach (self::greenTechRates() as $type => $_rate) {
            $full = (int) ($perType[$type] ?? 0);
            if ($full > 0) {
                $ordered[$type] = $full;
            }
        }
        $sum = (int) array_sum($ordered);
        if ($sum <= $cap) {
            return $ordered;
        }
        $left = $sum - $cap;
        $types = array_keys($ordered);
        for ($i = count($types) - 1; $i >= 0 && $left > 0; $i--) {
            $type = $types[$i];
            $cut = min($ordered[$type], $left);
            $ordered[$type] -= $cut;
            $left -= $cut;
            if ($ordered[$type] <= 0) {
                unset($ordered[$type]);
            }
        }
        return $ordered;
    }

    /**
     * Underlag per husarbete-typ. Total från Fortnox när den inte ligger över
     * à-pris × antal (rabatt). En högre Total är moms eller ett gammalt
     * radbelopp och får inte höja en typ, till exempel Solceller, över det
     * belopp Fortnox räknar som möjligt. Rader med husarbete avstängt räknas
     * inte, även om typen fortfarande står kvar.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,float>
     */
    public static function houseworkBases(array $rows): array
    {
        $prices = [
            'CHARGINGSTATIONELECTRICVEHICLE' => 0.0,
            'SOLARCELLS' => 0.0,
            'STORAGESELFPRODUCEDELECTRICITY' => 0.0,
        ];
        foreach ($rows as $row) {
            if (!is_array($row) || self::houseworkRowSkipped($row)) {
                continue;
            }
            $type = (string) ($row['HouseWorkType'] ?? '');
            if (!isset($prices[$type])) {
                continue;
            }
            $prices[$type] += self::houseworkRowAmount($row);
        }
        return $prices;
    }

    private static function houseworkRowSkipped(array $row): bool
    {
        if (!array_key_exists('HouseWork', $row)) {
            return false;
        }
        $flag = $row['HouseWork'];
        if ($flag === false || $flag === 0 || $flag === 0.0) {
            return true;
        }
        if (!is_string($flag)) {
            return false;
        }
        $flag = strtolower(trim($flag));
        return $flag === '0' || $flag === 'false' || $flag === 'no';
    }

    private static function houseworkRowAmount(array $row): float
    {
        $priced = self::houseworkPriceQuantity($row);
        if (isset($row['Total']) && is_numeric($row['Total'])) {
            $total = (float) $row['Total'];
            if ($priced === null || $total <= $priced + 1.0) {
                return $total;
            }
            return $priced;
        }
        return $priced ?? 0.0;
    }

    private static function houseworkPriceQuantity(array $row): ?float
    {
        if (!isset($row['Price']) || !is_numeric($row['Price'])) {
            return null;
        }
        $price = (float) $row['Price'];
        $qtyRaw = $row['DeliveredQuantity'] ?? $row['OrderedQuantity'] ?? 1;
        if (is_string($qtyRaw)) {
            $qtyRaw = str_replace(',', '.', trim($qtyRaw));
        }
        $qty = is_numeric($qtyRaw) ? (float) $qtyRaw : 1.0;
        if ($qty <= 0) {
            $qty = 1.0;
        }
        return $price * $qty;
    }

    /**
     * Möjligt belopp per arbetstyp: floor(underlag × sats). Typer utan underlag utelämnas.
     *
     * @param array<string,float> $bases
     * @return array<string,int>
     */
    public static function greenTechPossibleByType(array $bases): array
    {
        $out = [];
        foreach (self::greenTechRates() as $type => $rate) {
            $base = (float) ($bases[$type] ?? 0);
            if ($base <= 0) {
                continue;
            }
            $full = (int) floor($base * $rate);
            if ($full > 0) {
                $out[$type] = $full;
            }
        }
        return $out;
    }

    /**
     * Möjlig skattereduktion: summan av floor(underlag × sats) per typ,
     * högst personer × 50 000 kr. Utan $people räknas en person.
     */
    public static function greenTechPossible(array $bases, int $people = 1): int
    {
        $sum = (int) array_sum(self::greenTechPossibleByType($bases));
        return min($sum, self::greenTechPeopleCap($people));
    }

    public static function taxReductionAskedSum(array $row): int
    {
        $amounts = $row['TaxReductionAmounts'] ?? $row['taxReductionAmounts'] ?? [];
        if (is_array($amounts) && (isset($amounts['AskedAmount']) || isset($amounts['WorkType']))) {
            $amounts = [$amounts];
        }
        if (!is_array($amounts)) {
            return 0;
        }
        $sum = 0;
        foreach ($amounts as $amount) {
            if (!is_array($amount) || !is_numeric($amount['AskedAmount'] ?? null)) {
                continue;
            }
            $sum += (int) round((float) $amount['AskedAmount']);
        }
        return $sum;
    }

    /**
     * Fördela målbeloppet per person och arbetstyp.
     * Ingen typ får AskedAmount över floor(underlag × sats). Är målet högre
     * än summan av de taken klampas det dit. Överskottet läggs inte på
     * första typen (Solceller när laddbox saknas).
     *
     * @param array<string,float> $bases
     * @return list<list<array{WorkType:string,AskedAmount:int}>>
     */
    public static function greenTechSplits(array $bases, int $people, int $targetTotal): array
    {
        $people = max(1, $people);
        $perType = self::greenTechClampToPeopleCap(self::greenTechPossibleByType($bases), $people);
        $sum = (int) array_sum($perType);
        if ($targetTotal < 0) {
            $targetTotal = 0;
        }
        if ($targetTotal > $sum) {
            $targetTotal = $sum;
        }
        if ($sum > $targetTotal) {
            $left = $sum - $targetTotal;
            $types = array_keys($perType);
            for ($i = count($types) - 1; $i >= 0 && $left > 0; $i--) {
                $type = $types[$i];
                $cut = min($perType[$type], $left);
                $perType[$type] -= $cut;
                $left -= $cut;
                if ($perType[$type] <= 0) {
                    unset($perType[$type]);
                }
            }
        }
        return self::greenTechSplitsFromTypes($perType, $people);
    }

    /**
     * Fördela färdiga belopp per arbetstyp på personerna. Resten hamnar på sista personen.
     *
     * @param array<string,int> $perType
     * @return list<list<array{WorkType:string,AskedAmount:int}>>
     */
    public static function greenTechSplitsFromTypes(array $perType, int $people): array
    {
        $people = max(1, $people);
        $ordered = self::greenTechClampToPeopleCap($perType, $people);
        $splits = [];
        for ($i = 0; $i < $people; $i++) {
            $splits[$i] = [];
        }
        foreach ($ordered as $type => $full) {
            $share = intdiv($full, $people);
            $rem = $full - $share * $people;
            for ($i = 0; $i < $people; $i++) {
                $amount = $share + ($i === $people - 1 ? $rem : 0);
                if ($amount <= 0) {
                    continue;
                }
                $splits[$i][] = ['WorkType' => $type, 'AskedAmount' => $amount];
            }
        }
        return $splits;
    }

    /**
     * Ansökt belopp per arbetstyp, summerat över personerna.
     *
     * @param list<array<string,mixed>> $hydrated
     * @return array<string,int>
     */
    public static function greenTechAskedByType(array $hydrated): array
    {
        $out = [];
        foreach ($hydrated as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (self::taxReductionAmountRows($row) as $amount) {
                $out[$amount['WorkType']] = ($out[$amount['WorkType']] ?? 0) + $amount['AskedAmount'];
            }
        }
        return $out;
    }

    /**
     * Belopp som får skrivas medan Fortnox fortfarande har de gamla raderna.
     * En typ får bara sänkas till det som både gammalt och nytt underlag rymmer.
     * Höjning väntar tills de nya raderna är sparade, annars svarar Fortnox att
     * ansökan överskrider möjligt belopp för den typen.
     * En typ som försvinner kan inte utelämnas än: «den totala ansökta summan
     * för en typ får inte vara 0» så länge raden finns. Den parkeras på en
     * krona per person, och samma summa tas från en typ som blir kvar, så att
     * orderraderna rymmer totalsumman. Efter radskrivningen tar synken bort
     * kronan.
     *
     * @param array<string,float> $beforeBases
     * @param array<string,float> $afterBases
     * @param array<string,int> $askedByType
     * @return array{update:bool,per_type:array<string,int>,asked:int}
     */
    public static function greenTechHoldBeforeRows(array $beforeBases, array $afterBases, array $askedByType, int $people = 1): array
    {
        $people = max(1, $people);
        $old = self::greenTechPossibleByType($beforeBases);
        $new = self::greenTechPossibleByType($afterBases);
        $perType = [];
        $parked = [];
        $update = false;
        $types = array_values(array_unique(array_merge(array_keys($askedByType), array_keys($old), array_keys($new))));
        foreach ($types as $type) {
            if (!isset(self::greenTechRates()[$type])) {
                continue;
            }
            $asked = max(0, (int) ($askedByType[$type] ?? 0));
            $oldCap = (int) ($old[$type] ?? 0);
            $newCap = (int) ($new[$type] ?? 0);
            if ($newCap <= 0 && $asked > 0 && $oldCap > 0) {
                $keep = min($people, $oldCap);
                if ($keep > 0) {
                    $parked[$type] = $keep;
                    if ($asked !== $keep) {
                        $update = true;
                    }
                    continue;
                }
            }
            // Gammalt underlag 0 betyder att raden inte räknades (husarbete av).
            // De nya raderna rymmer typen, så befintligt belopp får ligga kvar.
            // min(0, nytt) skulle nollställa typen och Fortnox svarar «får inte vara 0».
            $ceiling = $newCap;
            if ($oldCap > 0) {
                $ceiling = min($ceiling, $oldCap);
            }
            $safe = min($asked, $ceiling);
            if ($safe !== $asked) {
                $update = true;
            }
            if ($safe > 0) {
                $perType[$type] = $safe;
            }
        }
        if ($parked !== []) {
            $need = (int) array_sum($perType) + (int) array_sum($parked) - (int) array_sum($new);
            $released = $need > 0 ? self::greenTechReleaseForPark($perType, $need) : $perType;
            if ($released === null) {
                $update = true;
            } else {
                $perType = $released;
                foreach ($parked as $type => $amount) {
                    $perType[$type] = $amount;
                }
                $update = true;
            }
        }
        $beforeCap = (int) array_sum($perType);
        $perType = self::greenTechClampToPeopleCap($perType, $people);
        if ((int) array_sum($perType) !== $beforeCap) {
            $update = true;
        }
        return [
            'update' => $update,
            'per_type' => $perType,
            'asked' => (int) array_sum($perType),
        ];
    }

    /**
     * Frigör kronor från typer som blir kvar, utan att nolla någon av dem.
     * Null när det inte finns tillräckligt att ta av.
     *
     * @param array<string,int> $perType
     * @return array<string,int>|null
     */
    private static function greenTechReleaseForPark(array $perType, int $need): ?array
    {
        if ($need <= 0) {
            return $perType;
        }
        $order = array_reverse(array_keys(self::greenTechRates()));
        foreach ($order as $type) {
            if ($need <= 0) {
                break;
            }
            $current = (int) ($perType[$type] ?? 0);
            if ($current <= 1) {
                continue;
            }
            $cut = min($need, $current - 1);
            $perType[$type] = $current - $cut;
            $need -= $cut;
        }
        return $need > 0 ? null : $perType;
    }
}
