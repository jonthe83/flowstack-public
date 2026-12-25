<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skapa eller hitta kund i kundens egen Spiris. Ändrar aldrig en befintlig kund (ingen PUT) och skapar aldrig betalningsvillkor.
 * Personnummer/orgnr används bara som sökvillkor och som CorporateIdentityNumber på en ny kund; de loggas aldrig.
 * Fältnamn och obligatoriska fält enligt openapi (CustomerApi: Name ≤ 50, InvoiceCity ≤ 50, InvoicePostalCode ≤ 10,
 * InvoiceAddress1 ≤ 50, IsActive, IsPrivatePerson, TermsOfPaymentId).
 */

const FLOW_SPIRIS_ERR_NO_ADDRESS = 'Kontakten saknar postnummer eller ort.';
const FLOW_SPIRIS_ERR_NO_TERMS = 'Hittade inget betalningsvillkor i Spiris.';

/**
 * Valideras före varje HTTP-anrop och databasskrivning. Kastar FlowSpirisContactException med läsbar text. Trunkerar aldrig tyst.
 *
 * @param array{name:string,company:bool,idnr:string,email:string,phone:string,address:array<string,string>} $p
 */
function flow_spiris_contact_validate(array $p): void
{
    $name = trim((string) ($p['name'] ?? ''));
    $a = is_array($p['address'] ?? null) ? $p['address'] : [];
    $gata = trim((string) ($a['gata'] ?? ''));
    $postnr = trim((string) ($a['postnr'] ?? ''));
    $ort = trim((string) ($a['ort'] ?? ''));
    if ($name === '') {
        throw new FlowSpirisContactException('Kontakten saknar namn.');
    }
    if (mb_strlen($name) > 50) {
        throw new FlowSpirisContactException('Namnet är för långt för Spiris (högst 50 tecken). Korta ner det på kontakten.');
    }
    if ($postnr === '' || $ort === '') {
        throw new FlowSpirisContactException(FLOW_SPIRIS_ERR_NO_ADDRESS);
    }
    if (mb_strlen($ort) > 50 || mb_strlen($postnr) > 10 || mb_strlen($gata) > 50) {
        throw new FlowSpirisContactException('Adressen är för lång för Spiris (gata och ort högst 50 tecken, postnummer högst 10). Korta ner den på kontakten.');
    }
    $digits = strlen((string) preg_replace('/\D+/', '', (string) ($p['idnr'] ?? '')));
    // Utan sökbart villkor går en tidigare skapad kund aldrig att hitta igen: ett nytt klick gav en dubblett.
    if (trim((string) ($p['email'] ?? '')) === '' && !in_array($digits, [10, 12], true)) {
        throw new FlowSpirisContactException('Kontakten behöver e-post eller person-/organisationsnummer innan kunden kan skapas i Spiris.');
    }
}

trait SpirisKundGenerell
{
    /** @var array<string, mixed>|null */
    private ?array $companySettingsCache = null;

    /** @return array<string, mixed> Bolagsinställningar (en gång per objekt). */
    public function companySettings(): array
    {
        return $this->companySettingsCache ??= $this->request('GET', '/companysettings');
    }

    /** Bolagets standardvillkor om det finns och får användas, annars exakt ett 30-dagars. Skapar aldrig villkor. */
    public function termsOfPaymentId(): string
    {
        $list = $this->request('GET', '/termsofpayments');
        $list = is_array($list['Data'] ?? null) ? $list['Data'] : $list; // tolererar både Data-hölje och ren lista
        $ok = [];
        foreach ($list as $t) {
            if (is_array($t) && flow_spiris_id_ok((string) ($t['Id'] ?? '')) && ($t['AvailableForSales'] ?? null) !== false) {
                $ok[] = $t;
            }
        }
        $default = (string) ($this->companySettings()['TermsOfPaymentId'] ?? '');
        foreach ($ok as $t) {
            if ($default !== '' && strcasecmp($default, (string) $t['Id']) === 0) {
                return (string) $t['Id'];
            }
        }
        $thirty = array_values(array_filter($ok, static fn (array $t): bool => ($t['NumberOfDays'] ?? null) === 30));
        if (count($thirty) === 1) {
            return (string) $thirty[0]['Id'];
        }

        throw new FlowSpirisContactException(FLOW_SPIRIS_ERR_NO_TERMS);
    }

    private function idDigits(string $v): string
    {
        return preg_replace('/\D+/', '', $v) ?? '';
    }

    /**
     * Aktiva kunder (Id, CustomerNumber) ur ett svar. Ogiltigt Id eller nummer hoppas över: inget ur svaret används utan kontroll.
     *
     * @param array<string, mixed> $resp
     * @return list<array<string, mixed>>
     */
    private function activeCustomers(array $resp): array
    {
        $out = [];
        foreach (is_array($resp['Data'] ?? null) ? $resp['Data'] : [] as $c) {
            if (is_array($c) && ($c['IsActive'] ?? true) !== false && flow_spiris_id_ok((string) ($c['Id'] ?? '')) && flow_spiris_number_ok((string) ($c['CustomerNumber'] ?? ''))) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /** True när sökningen har fler sidor än den första: då är träffen inte entydig. */
    private function hasMorePages(array $resp): bool
    {
        return (int) ($resp['Meta']['TotalNumberOfPages'] ?? 1) > 1;
    }

    /**
     * Bara en entydig träff kopplas: exakt en aktiv kund med samma id-nummer (två id-träffar ⇒ null, ingen e-postgissning), annars (inga id-träffar) exakt en aktiv kund med exakt samma e-post och
     * utan ett annat id-nummer än kontaktens. Annars null (en ny kund skapas).
     *
     * @return array{Id:string,CustomerNumber:string}|null
     */
    private function findExisting(string $digits, string $email): ?array
    {
        if ($digits !== '') {
            $ten = substr($digits, -10);
            $variants = array_values(array_unique(array_filter([
                substr($ten, 0, 6) . '-' . substr($ten, 6), $ten,
                strlen($digits) === 12 ? substr($digits, 0, 8) . '-' . substr($digits, 8) : '',
                strlen($digits) === 12 ? $digits : '',
            ])));
            $hits = [];
            $more = false;
            foreach ($variants as $v) {
                $resp = $this->request('GET', self::listPath('/customers', 'CorporateIdentityNumber eq ' . self::odataStr($v)));
                $more = $more || $this->hasMorePages($resp);
                foreach ($this->activeCustomers($resp) as $c) {
                    if (substr($this->idDigits((string) ($c['CorporateIdentityNumber'] ?? '')), -10) === $ten) {
                        $hits[(string) $c['Id']] = $c;
                    }
                }
            }
            if (count($hits) > 1 || ($hits !== [] && $more)) {
                return null; // som Fortnox: två id-träffar ⇒ ny kund, ingen gissning via e-post
            }
            if (count($hits) === 1 && !$more) {
                $c = reset($hits);

                return ['Id' => (string) $c['Id'], 'CustomerNumber' => (string) $c['CustomerNumber']];
            }
        }
        if ($email !== '') {
            $resp = $this->request('GET', self::listPath('/customers', 'EmailAddress eq ' . self::odataStr($email)));
            $hits = array_values(array_filter($this->activeCustomers($resp), static fn (array $c): bool => strcasecmp(trim((string) ($c['EmailAddress'] ?? '')), $email) === 0));
            if (count($hits) === 1 && !$this->hasMorePages($resp)) {
                $org = $this->idDigits((string) ($hits[0]['CorporateIdentityNumber'] ?? ''));
                if ($org === '' || ($digits !== '' && substr($org, -10) === substr($digits, -10))) {
                    return ['Id' => (string) $hits[0]['Id'], 'CustomerNumber' => (string) $hits[0]['CustomerNumber']];
                }
            }
        }

        return null;
    }

    /**
     * @param array{name:string,company:bool,idnr:string,email:string,phone:string,address:array<string,string>} $p
     * @return array{id:string,number:string,created:bool}
     */
    public function upsertCustomerFromContact(array $p): array
    {
        flow_spiris_contact_validate($p);
        $idnr = trim((string) ($p['idnr'] ?? ''));
        $email = trim((string) ($p['email'] ?? ''));
        $phone = trim((string) ($p['phone'] ?? ''));
        $a = $p['address'];
        $digits = $this->idDigits($idnr);
        $digits = in_array(strlen($digits), [10, 12], true) ? $digits : '';
        $existing = $this->findExisting($digits, $email);
        if ($existing !== null) {
            return ['id' => $existing['Id'], 'number' => $existing['CustomerNumber'], 'created' => false];
        }
        $customer = [
            'Name' => trim($p['name']),
            'IsPrivatePerson' => empty($p['company']),
            'IsActive' => true,
            'TermsOfPaymentId' => $this->termsOfPaymentId(),
            'InvoicePostalCode' => trim((string) $a['postnr']),
            'InvoiceCity' => trim((string) $a['ort']),
            'InvoiceCountryCode' => 'SE', // kontaktmodellen saknar land
        ];
        if (trim((string) ($a['gata'] ?? '')) !== '') {
            $customer['InvoiceAddress1'] = trim((string) $a['gata']);
        }
        if ($digits !== '') {
            $customer['CorporateIdentityNumber'] = flow_orgnr_normalize($idnr);
        }
        if ($email !== '') {
            $customer['EmailAddress'] = $email;
        }
        if ($phone !== '') {
            $customer[preg_match('/\A(\+467|07)/', $phone) === 1 ? 'MobilePhone' : 'Telephone'] = $phone;
        }
        // CustomerNumber utelämnas: Spiris tilldelar. Svaret (201) är objektet direkt, utan Data-hölje.
        $created = $this->request('POST', '/customers', $customer);
        $id = (string) ($created['Id'] ?? '');
        $number = (string) ($created['CustomerNumber'] ?? '');
        if (!flow_spiris_id_ok($id) || !flow_spiris_number_ok($number)) {
            throw new Exception('Spiris skapade ingen kund');
        }

        return ['id' => $id, 'number' => $number, 'created' => true];
    }
}
