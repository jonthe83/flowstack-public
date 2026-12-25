<?php

/**
 * Skapa eller hitta kund i kundens egen Fortnox för den gemensamma appen (konto 'App', src/fortnox_app_oauth.php).
 * Ingen flow-logik: ingen grön teknik, inga artiklar, inga två bolag. Ändrar aldrig en befintlig kund (ingen PUT).
 * Testledsfiltret gäller även här: det delade request() (testLeadWrite) sväljer en skrivning för testdata (testadress, testnamn,
 * example-adresser) även för kontot 'App' och ger då talet 'TEST' i stället för ett kundnummer, som koden nedan nekar (ingen
 * koppling sparas). Det är ett delat skydd, inget som körs före anropet här. Personnummer och orgnr skickas bara som
 * sökvillkor och som OrganisationNumber på en ny kund; de loggas aldrig.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Läsbar text som får visas för användaren som den är. Allt annat från Fortnox-anropet går via flow_fortnox_contact_error. */
final class FlowFortnoxContactException extends InvalidArgumentException
{
}

trait FortnoxKundGenerell
{
    /**
     * @param array{name:string,company:bool,idnr:string,email:string,phone:string,address:array<string,string>} $c
     * @return array{number:string,created:bool}
     */
    public function upsertCustomerFromContact(array $c): array
    {
        if ($this->account !== 'App') {
            throw new LogicException('Skapa kund hör bara till den gemensamma Fortnox-appen.');
        }
        $name = trim((string) ($c['name'] ?? ''));
        if ($name === '') {
            throw new FlowFortnoxContactException('Kontakten saknar namn.');
        }
        $idnr = trim((string) ($c['idnr'] ?? ''));
        $email = trim((string) ($c['email'] ?? ''));
        $phone = trim((string) ($c['phone'] ?? ''));
        $address = is_array($c['address'] ?? null) ? $c['address'] : [];
        $company = !empty($c['company']);
        $digits = $this->pnrDigits($idnr);
        $hasIdnr = $digits !== '' && in_array(strlen($digits), [10, 12], true);
        // Utan sökbart villkor går en tidigare skapad kund aldrig att hitta igen: ett nytt klick gav en dubblett.
        if (!$hasIdnr && $email === '') {
            throw new FlowFortnoxContactException('Kontakten behöver e-post eller person-/organisationsnummer innan kunden kan skapas i Fortnox.');
        }
        $existing = $hasIdnr ? $this->pickHighestActive($this->searchCustomersByPnr($idnr)) : '';
        if ($existing === '' && $email !== '') {
            $existing = $this->uniqueEmailMatch($email, $hasIdnr ? $digits : '');
        }
        if ($existing !== '') {
            return ['number' => $existing, 'created' => false];
        }
        $customer = ['Name' => $name, 'Type' => $company ? 'COMPANY' : 'PRIVATE'];
        if ($hasIdnr) {
            $customer['OrganisationNumber'] = flow_orgnr_normalize($idnr);
        }
        if ($email !== '') {
            $customer['Email'] = $email;
        }
        if ($phone !== '') {
            $customer['Phone1'] = $phone;
        }
        $customer = array_merge($customer, $this->addressFields($address));
        $created = $this->request('POST', '/customers', ['Customer' => $customer]);
        $number = $this->customerNumber(is_array($created['Customer'] ?? null) ? $created['Customer'] : $created);
        // 'TEST' = det delade testledsfiltret i request() svalde skrivningen: ingen kund finns, och ingen koppling får sparas.
        if (strcasecmp($number, 'TEST') === 0) {
            throw new Exception('Fortnox testfilter svalde skrivningen');
        }
        if ($number === '') {
            throw new Exception('Fortnox skapade ingen kund');
        }

        return ['number' => $number, 'created' => true];
    }

    /**
     * Kopplar bara en entydig e-postträff: exakt en aktiv kund med exakt den e-posten, och utan ett annat organisationsnummer
     * än kontaktens (en kund med annat nummer är en annan person eller ett annat företag). Annars '' och en ny kund skapas.
     */
    private function uniqueEmailMatch(string $email, string $digits): string
    {
        $hits = [];
        foreach ($this->customersFromResponse($this->request('GET', '/customers?email=' . rawurlencode($email))) as $customer) {
            if (is_array($customer) && $this->customerIsActive($customer) && strcasecmp(trim((string) ($customer['Email'] ?? '')), $email) === 0) {
                $hits[] = $customer;
            }
        }
        if (count($hits) !== 1) {
            return '';
        }
        $org = $this->pnrDigits((string) ($hits[0]['OrganisationNumber'] ?? ''));
        $same = $digits !== '' && $org !== '' && substr($org, -10) === substr($digits, -10);

        return $org === '' || $same ? $this->customerNumber($hits[0]) : '';
    }
}
