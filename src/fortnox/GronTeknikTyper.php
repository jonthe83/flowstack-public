<?php

/**
 * Grön teknik: typer, fördelning per typ och skrivning.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxGronTeknikTyper
{
    /**
     * Arbetstyper som orderraderna rymmer men som ansökan saknar eller bara
     * har en parkerad krona per person på. Det är inget tak användaren satt:
     * Fortnox godtar inte 0 för en typ som finns på raderna. Typen fylls till
     * hela möjliga beloppet, övriga typer behåller sitt ansökta belopp.
     *
     * @param array<string,float> $afterBases
     * @param array<string,int> $askedByType
     * @return array<string,int>|null null när ingen typ saknas
     */
    public static function greenTechFillMissingTypes(array $afterBases, array $askedByType, int $people = 1): ?array
    {
        $people = max(1, $people);
        $possible = self::greenTechPossibleByType($afterBases);
        $missing = false;
        $perType = [];
        foreach ($possible as $type => $cap) {
            $asked = max(0, (int) ($askedByType[$type] ?? 0));
            if ($asked <= $people && $cap > $asked) {
                $missing = true;
                $perType[$type] = $cap;
                continue;
            }
            if ($asked > 0) {
                $perType[$type] = min($asked, $cap);
            }
        }
        if (!$missing) {
            return null;
        }
        return self::greenTechClampToPeopleCap($perType, $people);
    }

    /**
     * Arbetstyper som fortfarande är ansökta men som de nya raderna inte
     * längre är märkta för. Nollpris på en kvarvarande typ räknas inte —
     * då ska ansökan behållas, inte tvingas mot DELETE.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<array<string,mixed>> $rows
     * @return list<string>
     */
    public static function greenTechLingeringTypes(array $hydrated, array $rows): array
    {
        $present = [];
        foreach ($rows as $row) {
            if (!is_array($row) || self::houseworkRowSkipped($row)) {
                continue;
            }
            $type = (string) ($row['HouseWorkType'] ?? '');
            if (isset(self::greenTechRates()[$type])) {
                $present[$type] = true;
            }
        }
        $out = [];
        foreach (self::greenTechAskedByType($hydrated) as $type => $amount) {
            if ($amount > 0 && !isset($present[$type])) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /**
     * Arbetstyp som Fortnox nämner i «överskrider möjligt belopp för den typen (Solceller)».
     */
    public static function workTypeFromTooHighMessage(string $message): ?string
    {
        $folded = function_exists('mb_strtolower') ? mb_strtolower($message, 'UTF-8') : strtolower($message);
        $needles = [
            'SOLARCELLS' => 'solcell',
            'STORAGESELFPRODUCEDELECTRICITY' => 'lagring',
            'CHARGINGSTATIONELECTRICVEHICLE' => 'laddning',
        ];
        foreach ($needles as $type => $needle) {
            if (str_contains($folded, $needle)) {
                return $type;
            }
        }
        $upper = strtoupper($message);
        foreach (array_keys(self::greenTechRates()) as $type) {
            if (str_contains($upper, $type)) {
                return $type;
            }
        }
        return null;
    }

    /**
     * @param list<list<array<string,mixed>>> $splits
     * @return array<string,int>
     */
    public static function greenTechPerTypeFromSplits(array $splits): array
    {
        $per = [];
        foreach ($splits as $person) {
            if (!is_array($person)) {
                continue;
            }
            foreach (self::positiveTaxAmounts($person) as $amount) {
                $per[$amount['WorkType']] = ($per[$amount['WorkType']] ?? 0) + $amount['AskedAmount'];
            }
        }
        return $per;
    }

    /**
     * Sänk en krona per person på typen Fortnox pekar ut. Utan typnamn sänks sista typen.
     *
     * @param array<string,int> $perType
     * @return array<string,int>
     */
    public static function shrinkGreenTechTypes(array $perType, string $message, int $people): array
    {
        $cut = max(1, $people);
        $named = self::workTypeFromTooHighMessage($message);
        $order = array_keys(self::greenTechRates());
        if ($named !== null && (int) ($perType[$named] ?? 0) > 0) {
            $order = [$named];
        } else {
            $order = array_reverse($order);
        }
        foreach ($order as $type) {
            $current = (int) ($perType[$type] ?? 0);
            if ($current <= 0) {
                continue;
            }
            $next = $current - $cut;
            if ($next > 0) {
                $perType[$type] = $next;
            } else {
                unset($perType[$type]);
            }
            return $perType;
        }
        return $perType;
    }

    /**
     * Belopp som får skickas till Fortnox. Nollrader tas bort: en typ som
     * försvunnit ska utelämnas, inte skickas som AskedAmount 0.
     *
     * @param list<array<string,mixed>> $amounts
     * @return list<array{WorkType:string,AskedAmount:int}>
     */
    public static function positiveTaxAmounts(array $amounts): array
    {
        $out = [];
        foreach ($amounts as $amount) {
            if (!is_array($amount)) {
                continue;
            }
            $type = strtoupper(trim((string) ($amount['WorkType'] ?? $amount['workType'] ?? '')));
            $raw = $amount['AskedAmount'] ?? $amount['askedAmount'] ?? null;
            if ($type === '' || !is_numeric($raw)) {
                continue;
            }
            $asked = (int) round((float) $raw);
            if ($asked <= 0) {
                continue;
            }
            $out[] = ['WorkType' => $type, 'AskedAmount' => $asked];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return list<array{WorkType:string,AskedAmount:int}>
     */
    public static function taxReductionAmountRows(array $row): array
    {
        $amounts = $row['TaxReductionAmounts'] ?? $row['taxReductionAmounts'] ?? [];
        if (is_array($amounts) && (isset($amounts['AskedAmount']) || isset($amounts['WorkType']) || isset($amounts['askedAmount']) || isset($amounts['workType']))) {
            $amounts = [$amounts];
        }
        return is_array($amounts) ? self::positiveTaxAmounts($amounts) : [];
    }

    /**
     * Arbetstyper som fanns på ansökan och som de nya beloppen inte längre har.
     * Fortnox godtar inte att den totala summan för en sådan typ blir 0.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array<string,mixed>>> $splits
     * @return list<string>
     */
    public static function greenTechDroppedTypes(array $hydrated, array $splits): array
    {
        $before = [];
        foreach ($hydrated as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (self::taxReductionAmountRows($row) as $amount) {
                $before[$amount['WorkType']] = ($before[$amount['WorkType']] ?? 0) + $amount['AskedAmount'];
            }
        }
        $after = [];
        foreach ($splits as $person) {
            if (!is_array($person)) {
                continue;
            }
            foreach (self::positiveTaxAmounts($person) as $amount) {
                $after[$amount['WorkType']] = ($after[$amount['WorkType']] ?? 0) + $amount['AskedAmount'];
            }
        }
        $dropped = [];
        foreach ($before as $type => $sum) {
            if ($sum > 0 && ($after[$type] ?? 0) <= 0) {
                $dropped[] = $type;
            }
        }
        return $dropped;
    }

    /**
     * Hur ansökan ska skrivas. replace betyder att en typ försvunnit: den
     * gamla ansökan tas bort och skrivs om utan nollrad för den typen.
     *
     * @param list<array<string,mixed>> $hydrated
     * @param list<list<array<string,mixed>>> $splits
     * @return array{replace:bool,amounts:list<list<array{WorkType:string,AskedAmount:int}>>}
     */
    public static function greenTechAmountWrite(array $hydrated, array $splits): array
    {
        $people = max(count($hydrated), count($splits), 1);
        $amounts = [];
        for ($i = 0; $i < $people; $i++) {
            $person = $splits[$i] ?? [];
            $amounts[] = self::positiveTaxAmounts(is_array($person) ? $person : []);
        }
        return [
            'replace' => self::greenTechDroppedTypes($hydrated, $splits) !== [],
            'amounts' => $amounts,
        ];
    }

    private function extractHWPrices(array $order): array
    {
        $rows = $order['Order']['OrderRows'] ?? $order['OrderRows'] ?? [];
        if (!is_array($rows)) {
            return self::houseworkBases([]);
        }
        return self::houseworkBases($rows);
    }
}
