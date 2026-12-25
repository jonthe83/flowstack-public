<?php

/**
 * Kunduppslag på personnummer.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxKunder
{
    private function pnrDigits(string $pnr): string
    {
        return preg_replace('/\D+/', '', flow_idnr_clean($pnr)) ?? '';
    }

    private function pnrSearchQueries(string $pnr): array
    {
        $digits = $this->pnrDigits($pnr);
        $out = [];
        $add = static function (string $value) use (&$out): void {
            $value = trim($value);
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        };
        if (strlen($digits) === 12) {
            $ten = substr($digits, 2);
            $add($digits);
            $add(substr($digits, 0, 8) . '-' . substr($digits, 8));
            $add($ten);
            $add(substr($ten, 0, 6) . '-' . substr($ten, 6));
        } elseif (strlen($digits) === 10) {
            $add($digits);
            $add(substr($digits, 0, 6) . '-' . substr($digits, 6));
        } elseif ($digits !== '') {
            $add($digits);
        }
        $add(flow_orgnr_normalize($pnr));
        $add(flow_pnr_normalize($pnr));
        return $out;
    }

    private function customerNumber(array $customer): string
    {
        return trim((string) ($customer['CustomerNumber'] ?? $customer['customerNumber'] ?? ''));
    }

    private function customerIsActive(array $customer): bool
    {
        if (array_key_exists('Active', $customer)) {
            return !empty($customer['Active']);
        }
        if (array_key_exists('active', $customer)) {
            return !empty($customer['active']);
        }
        return true;
    }

    private function customersFromResponse(array $found): array
    {
        $list = $found['Customers'] ?? $found['Customer'] ?? [];
        if ($list === []) {
            return [];
        }
        if (isset($list['CustomerNumber']) || isset($list['customerNumber'])) {
            return [$list];
        }
        return is_array($list) ? $list : [];
    }

    private function searchCustomersByPnr(string $pnr): array
    {
        $seen = [];
        $all = [];
        foreach ($this->pnrSearchQueries($pnr) as $query) {
            $found = $this->request('GET', '/customers?organisationnumber=' . rawurlencode($query));
            foreach ($this->customersFromResponse($found) as $customer) {
                if (!is_array($customer)) {
                    continue;
                }
                $number = $this->customerNumber($customer);
                if ($number === '' || isset($seen[$number])) {
                    continue;
                }
                $seen[$number] = true;
                $all[] = $customer;
            }
        }
        return $all;
    }

    private function pickHighestNumber(array $numbers): string
    {
        $numbers = array_values(array_filter($numbers, static fn($n): bool => is_string($n) && $n !== ''));
        if ($numbers === []) {
            return '';
        }
        usort($numbers, static function (string $a, string $b): int {
            if (ctype_digit($a) && ctype_digit($b)) {
                return ((int) $b) <=> ((int) $a);
            }
            return strcmp($b, $a);
        });
        return $numbers[0];
    }

    private function pickHighestActive(array $customers, array $skip = []): string
    {
        $active = [];
        foreach ($customers as $customer) {
            if (!is_array($customer) || !$this->customerIsActive($customer)) {
                continue;
            }
            $number = $this->customerNumber($customer);
            if ($number === '' || isset($skip[$number])) {
                continue;
            }
            $active[] = $number;
        }
        return $this->pickHighestNumber($active);
    }

    private function pickHighestExisting(array $customers, array $skip = []): string
    {
        $numbers = [];
        foreach ($customers as $customer) {
            if (!is_array($customer)) {
                continue;
            }
            $number = $this->customerNumber($customer);
            if ($number === '' || isset($skip[$number])) {
                continue;
            }
            $numbers[] = $number;
        }
        return $this->pickHighestNumber($numbers);
    }

    private function isMissingOrInactiveError(string $message): bool
    {
        return (bool) preg_match('/inaktiv|inte var aktiv|kunden finns inte|not active|inactive|does not exist/i', $message);
    }
}
