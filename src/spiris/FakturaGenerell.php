<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fakturautkast (customerinvoicedrafts) i kundens egen Spiris: bara ett UTKAST för en redan kopplad kund, inga rader, belopp, ROT/RUT.
 * Aldrig /convert, print, skicka eller bokför. Skapar aldrig kund. Obligatoriska fält enligt openapi (CustomerInvoiceDraftApi):
 * CustomerId, EuThirdParty, RotReducedInvoicingType. Om Spiris godtar ett utkast utan rader är OBEVISAT (sandbox-smoke);
 * flow_spiris_invoice_draft_payload($guid, true) bygger en enda textrad om Spiris kräver minst en rad, men används inte.
 */

const FLOW_SPIRIS_INVOICE_NEED_CUSTOMER = 'Skapa kund först.';
const FLOW_SPIRIS_INVOICE_ERR_GONE = 'Kunden finns inte längre i Spiris, så inget fakturautkast skapades. Kontrollera kunden i Spiris.';
const FLOW_SPIRIS_INVOICE_ERR_NO_INVOICING = 'Ert Spiris-abonnemang eller er roll saknar fakturering.';
const FLOW_SPIRIS_INVOICE_ERR_REJECTED = 'Spiris godtog inte fakturautkastet. Kontrollera kunden och räkenskapsåret i Spiris.';
const FLOW_SPIRIS_INVOICE_ERR_UNKNOWN = 'Spiris svarade inte säkert. Fakturautkastet kan ha skapats; kontrollera i Spiris innan du klickar igen.';

/**
 * Nyttolasten till POST /customerinvoicedrafts. $textRow=true lägger EN textrad utan belopp (reserv om Spiris kräver en rad).
 *
 * @return array<string, mixed>
 */
function flow_spiris_invoice_draft_payload(string $customerGuid, bool $textRow = false): array
{
    $p = [
        'CustomerId' => $customerGuid,
        'EuThirdParty' => false,
        'RotReducedInvoicingType' => 0,
        'InvoiceDate' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d'),
        'IsCreditInvoice' => false,
    ];
    if ($textRow) {
        $p['Rows'] = [['IsTextRow' => true, 'Text' => 'Skapad från Flowstack', 'ReversedConstructionServicesVatFree' => false]];
    }

    return $p;
}

trait SpirisFakturaGenerell
{
    /** @return array{id:string,number:string} number är '' när Spiris inte ger något utkastsnummer. */
    public function createInvoiceDraft(string $customerGuid): array
    {
        if (!flow_spiris_id_ok($customerGuid)) {
            throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_NEED_CUSTOMER);
        }
        try {
            $cust = $this->request('GET', '/customers/' . $customerGuid);
        } catch (SpirisApiException $e) {
            // Sandbox: okänd kund ger 400 + ErrorCode 3000 (ResourceNotFound), inte 404. Bara här; den globala felkartan rörs inte.
            $gone = $e->httpStatus === 404 || ($e->httpStatus === 400 && $e->errorCode === 3000);
            throw $gone ? new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_GONE) : $e;
        }
        if (($cust['IsActive'] ?? true) === false) {
            throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_GONE);
        }
        try {
            $created = $this->request('POST', '/customerinvoicedrafts', flow_spiris_invoice_draft_payload($customerGuid)); // aldrig en andra POST
        } catch (SpirisApiException $e) {
            // Kunden gick att läsa med samma token (ea:sales): 403 på själva skrivningen är saknad fakturering/roll.
            if ($e->httpStatus === 403) {
                throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_NO_INVOICING);
            }
            // Taket (4010) vinner över 400-mappningen.
            if ($e->reason === 'rate') {
                throw $e;
            }
            // Orsaken till 400/422 är okänd (rader, kund, räkenskapsår): neutral text, ingen omkörning med textrad.
            if ($e->httpStatus === 400 || $e->httpStatus === 422) {
                throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_REJECTED);
            }
            // Transportfel/timeout (0) eller 5xx: POST kan ha nått Spiris. Övriga 4xx är ett definitivt nej.
            throw $e->httpStatus === 0 || $e->httpStatus >= 500 ? new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_UNKNOWN) : $e;
        }
        $id = (string) ($created['Id'] ?? '');
        if (!flow_spiris_id_ok($id)) { // 2xx utan giltigt Id: utkastet kan ändå finnas ⇒ okänt utfall, låset kvar
            throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_UNKNOWN);
        }
        $number = '';
        foreach (['Number', 'VoucherNumber'] as $k) {
            $n = (string) ($created[$k] ?? '');
            if ($n !== '' && flow_spiris_number_ok($n)) {
                $number = $n;
                break;
            }
        }

        return ['id' => $id, 'number' => $number];
    }
}
