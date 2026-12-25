<?php

/**
 * Adress- och ägartolkning.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxAdress
{
    public static function pickField(array $raw, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $raw) || is_array($raw[$key])) {
                continue;
            }
            $value = trim((string) $raw[$key]);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /** Landssvans «Sverige»/«Sweden» hör inte hemma i gata, ort eller land. */
    private static function addressWithoutCountry(string $raw): string
    {
        if (function_exists('flow_kontakt_strip_country')) {
            return flow_kontakt_strip_country($raw);
        }
        $raw = trim($raw);
        $prev = null;
        while ($raw !== '' && $raw !== $prev) {
            $prev = $raw;
            $raw = preg_replace('/\s*,?\s*(?:sverige|sweden|suede|suède)\s*$/iu', '', $raw) ?? $raw;
            $raw = preg_replace('/\s*,\s*se\s*$/iu', '', $raw) ?? $raw;
            $raw = trim($raw, " ,");
        }
        return $raw;
    }

    private static function addressIsCountry(string $value): bool
    {
        return preg_match('/^(?:sverige|sweden|suede|suède|se)$/iu', trim($value)) === 1;
    }

    /** Postnummer som fem siffror. Annan text lämnas orörd. */
    private static function addressPostal(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 5) {
            return $digits;
        }
        return trim($raw);
    }

    private static function addressCity(string $city): string
    {
        $city = self::addressWithoutCountry($city);
        if ($city === '' || self::addressIsCountry($city)) {
            return '';
        }
        if (function_exists('flow_kontakt_city_name')) {
            $city = flow_kontakt_city_name($city);
        }
        return trim($city, " ,");
    }

    /**
     * Text efter husnummer (+ en bokstav) är ort när den är versal eller en känd ort.
     *
     * @return array{gata:string,ort:string}
     */
    private static function addressStreetAndCity(string $street): array
    {
        $street = trim($street);
        if (preg_match('/^(.+?\s+\d+(?:\s*[A-Za-zÅÄÖåäö])?)\s+(.+)$/u', $street, $m) !== 1) {
            return ['gata' => $street, 'ort' => ''];
        }
        $gata = trim($m[1]);
        $tail = trim($m[2]);
        if ($tail === '' || preg_match('/\d/u', $tail) === 1 || self::addressIsCountry($tail)) {
            return ['gata' => $street, 'ort' => ''];
        }
        if (preg_match('/^(\p{L})\s+(.+)$/u', $tail, $letter) === 1) {
            $gata = trim($gata . ' ' . $letter[1]);
            $tail = trim($letter[2]);
        }
        if (preg_match('/^(?:lgh|lägenhet|lagenhet|tr|bv|vån|van|nb|uppg|port)$/iu', $tail) === 1) {
            return ['gata' => $street, 'ort' => ''];
        }
        $known = function_exists('flow_kontakt_place_canon') ? flow_kontakt_place_canon($tail) : '';
        $capital = preg_match('/^\p{Lu}[\p{L}\'-]+(?:\s+\p{Lu}[\p{L}\'-]+)*$/u', $tail) === 1;
        if ($known === '' && !$capital) {
            return ['gata' => $street, 'ort' => ''];
        }
        return ['gata' => $gata, 'ort' => $known !== '' ? $known : $tail];
    }

    /** Tar bort en känd ort som hänger efter husnumret, med eller utan komma. */
    private static function addressStripCity(string $street, string $city): string
    {
        $city = trim($city);
        if ($street === '' || $city === '' || self::addressIsCountry($city)) {
            return $street;
        }
        $pattern = '/^(.*\d(?:\s*[A-Za-zÅÄÖåäö])?)\s*,?\s*' . preg_quote($city, '/') . '\s*$/iu';
        if (preg_match($pattern, $street, $m) === 1) {
            return trim($m[1], " ,");
        }
        return $street;
    }

    public static function parseDisplayAddress(string $line): array
    {
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
        $line = self::addressWithoutCountry($line);
        if ($line === '') {
            return [];
        }
        $postnr = '';
        $ort = '';
        $gata = $line;
        if (preg_match('/(?<!\d)(\d{3})\s?(\d{2})(?!\d)/u', $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            $postnr = $m[1][0] . $m[2][0];
            $gata = trim(substr($line, 0, (int) $m[0][1]), " ,");
            $ort = self::addressCity(trim(substr($line, (int) $m[0][1] + strlen($m[0][0])), " ,"));
        }
        if ($ort === '' && str_contains($gata, ',')) {
            $parts = array_values(array_filter(
                array_map('trim', explode(',', $gata)),
                static fn (string $part): bool => $part !== '' && !self::addressIsCountry($part)
            ));
            $last = $parts !== [] ? (string) $parts[count($parts) - 1] : '';
            if ($last !== '' && count($parts) > 1 && preg_match('/\d/u', $last) !== 1) {
                array_pop($parts);
                $ort = self::addressCity($last);
                $gata = implode(', ', $parts);
            }
        }
        if ($ort === '') {
            $split = self::addressStreetAndCity($gata);
            $gata = $split['gata'];
            $ort = self::addressCity($split['ort']);
        }
        $gata = self::addressWithoutCountry($gata);
        return [
            'gata' => $gata,
            'postnr' => $postnr,
            'ort' => $ort,
            'land' => '',
        ];
    }

    public static function collectAddress(array $raw): array
    {
        $nested = $raw['address'] ?? $raw['adress'] ?? $raw['delivery'] ?? null;
        if (is_array($nested)) {
            $fromNested = self::collectAddress($nested);
            if ($fromNested !== []) {
                return $fromNested;
            }
        }
        $gata = self::pickField($raw, ['gata', 'Address1', 'street', 'adress1', 'address1']);
        if ($gata === '' && is_string($raw['adress'] ?? null)) {
            $gata = trim((string) $raw['adress']);
        }
        if ($gata === '' && is_string($raw['address'] ?? null)) {
            $gata = trim((string) $raw['address']);
        }
        $postnr = self::pickField($raw, ['postnr', 'ZipCode', 'postnummer', 'zip', 'postalCode', 'zipcode']);
        $ort = self::addressCity(self::pickField($raw, ['ort', 'City', 'city', 'postort']));
        $land = self::addressWithoutCountry(self::pickField($raw, ['land', 'Country', 'country']));
        if (self::addressIsCountry($land)) {
            $land = '';
        }
        if ($gata !== '') {
            $parsed = self::parseDisplayAddress($gata);
            if ($parsed !== []) {
                $gata = (string) ($parsed['gata'] ?? $gata);
                if ($postnr === '' && ($parsed['postnr'] ?? '') !== '') {
                    $postnr = (string) $parsed['postnr'];
                }
                if ($ort === '' && ($parsed['ort'] ?? '') !== '') {
                    $ort = (string) $parsed['ort'];
                }
            }
            if ($ort !== '') {
                $gata = self::addressStripCity($gata, $ort);
            }
        }
        $gata = self::addressWithoutCountry($gata);
        $postnr = self::addressPostal($postnr);
        if ($gata === '' && $postnr === '' && $ort === '' && $land === '') {
            return [];
        }
        return [
            'gata' => $gata,
            'postnr' => $postnr,
            'ort' => $ort,
            'land' => $land,
        ];
    }

    public static function collectOwner(array $item): array
    {
        $name = self::pickField($item, ['name', 'namn', 'Namn', 'fullName', 'full_name', 'CustomerName', 'huvudsokande']);
        $pnr = self::pickField($item, ['personnummer', 'pnr', 'ssn', 'Personnummer', 'SocialSecurityNumber']);
        if ($name === '' || $pnr === '') {
            return [];
        }
        $addr = self::collectAddress($item);
        $owner = [
            'name' => $name,
            'personnummer' => $pnr,
        ];
        if ($addr !== []) {
            $owner['address'] = $addr;
            $owner['gata'] = (string) ($addr['gata'] ?? '');
            $owner['postnr'] = (string) ($addr['postnr'] ?? '');
            $owner['ort'] = (string) ($addr['ort'] ?? '');
            $owner['land'] = (string) ($addr['land'] ?? '');
        }
        return $owner;
    }

    public static function ownerList(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        if (isset($raw['name']) || isset($raw['namn']) || isset($raw['personnummer']) || isset($raw['pnr']) || isset($raw['ssn']) || isset($raw['address']) || isset($raw['adress'])) {
            return [$raw];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    public static function collectAddressFromOwners(array $body): array
    {
        foreach (['owners', 'agare', 'ägare', 'medsokande', 'medsökande'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            foreach (self::ownerList($body[$key]) as $item) {
                $addr = self::collectAddress($item);
                if ($addr !== []) {
                    return $addr;
                }
            }
        }
        return [];
    }

    private static function ownerSeenKey(string $name, string $pnr): string
    {
        $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        $digits = preg_replace('/\D+/', '', $pnr) ?? '';
        if (strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }
        return $digits . '|' . $fold;
    }

    private static function appendOwner(array &$out, array &$seen, array $item, bool $walkNested = true): void
    {
        $owner = self::collectOwner($item);
        if ($owner !== []) {
            $keySeen = self::ownerSeenKey((string) $owner['name'], (string) $owner['personnummer']);
            if (!isset($seen[$keySeen])) {
                $seen[$keySeen] = true;
                $out[] = $owner;
            }
        }
        if (!$walkNested) {
            return;
        }
        foreach (['medsokande', 'medsökande', 'agare', 'ägare'] as $nestedKey) {
            if (!isset($item[$nestedKey])) {
                continue;
            }
            foreach (self::ownerList($item[$nestedKey]) as $child) {
                self::appendOwner($out, $seen, $child, false);
            }
        }
    }

    public static function collectOwners(array $body): array
    {
        $out = [];
        $seen = [];
        foreach (['owners', 'medsokande', 'medsökande', 'agare', 'ägare'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            foreach (self::ownerList($body[$key]) as $item) {
                self::appendOwner($out, $seen, $item, true);
            }
        }
        return $out;
    }

    public static function requireOwners(array $body): array
    {
        $missing = [];
        foreach (['owners', 'medsokande', 'medsökande', 'agare', 'ägare'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            foreach (self::ownerList($body[$key]) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = self::pickField($item, ['name', 'namn', 'Namn', 'fullName', 'full_name', 'CustomerName', 'huvudsokande']);
                $pnr = self::pickField($item, ['personnummer', 'pnr', 'ssn', 'Personnummer', 'SocialSecurityNumber']);
                if ($name !== '' && $pnr === '') {
                    $missing[$name] = true;
                }
            }
        }
        if ($missing !== []) {
            throw new Exception('Personnummer saknas för medsökande (' . implode(', ', array_keys($missing)) . ').');
        }
        return self::collectOwners($body);
    }

    private static function houseWorkHours(string $hw): int
    {
        return match ($hw) {
            'CHARGINGSTATIONELECTRICVEHICLE' => 4,
            'SOLARCELLS' => 16,
            'STORAGESELFPRODUCEDELECTRICITY' => 24,
            default => 0,
        };
    }

    public static function wireAddressFields(array $address): array
    {
        $address = self::collectAddress($address) ?: $address;
        $street = trim((string) ($address['gata'] ?? $address['Address1'] ?? $address['street'] ?? $address['adress'] ?? ''));
        $zip = trim((string) ($address['postnr'] ?? $address['ZipCode'] ?? $address['postnummer'] ?? $address['zip'] ?? ''));
        $city = trim((string) ($address['ort'] ?? $address['City'] ?? $address['city'] ?? $address['postort'] ?? ''));
        if ($street === '' && $zip === '' && $city === '') {
            return [];
        }
        $out = [];
        if ($street !== '') {
            $out['Address1'] = $street;
        }
        if ($zip !== '') {
            $out['ZipCode'] = $zip;
        }
        if ($city !== '') {
            $out['City'] = $city;
        }
        return $out;
    }

    private function addressFields(array $address): array
    {
        return self::wireAddressFields($address);
    }

    private function deliveryAddressFields(array $address): array
    {
        $base = $this->addressFields($address);
        if ($base === []) {
            return [];
        }
        $out = [];
        if (isset($base['Address1'])) {
            $out['DeliveryAddress1'] = $base['Address1'];
        }
        if (isset($base['ZipCode'])) {
            $out['DeliveryZipCode'] = $base['ZipCode'];
        }
        if (isset($base['City'])) {
            $out['DeliveryCity'] = $base['City'];
        }
        if (isset($base['Country'])) {
            $out['DeliveryCountry'] = $base['Country'];
        }
        return $out;
    }

    private function withOrderAddress(array $order, array $address): array
    {
        return array_merge($order, $this->addressFields($address), $this->deliveryAddressFields($address));
    }

    // Order JSON has Address1/Address2/Comments — no PropertyDesignation (Fortnox /3/orders, go-fortnox Order).
    // The husarbete UI field Fastighetsbeteckning/Lägenhetsnr is TaxReduction.PropertyDesignation.
    // Address2 is the extra street line, not that field. Customer-card Fastighetsbeteckning is not in the Customer API.
    private function requirePropertyDesignation(string $fastighetsbeteckning): string
    {
        $fastighetsbeteckning = trim($fastighetsbeteckning);
        if ($fastighetsbeteckning === '') {
            throw new Exception('Fastighetsbeteckning saknas.');
        }
        return $fastighetsbeteckning;
    }
}
