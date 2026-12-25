<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/spiris_app_oauth.php';
require_once __DIR__ . '/spiris_links/SpirisLinkRepository.php';
require_once __DIR__ . '/spiris/SpirisAPI.php';

/**
 * Kontaktkortet: sektionen «Spiris» med «Skapa kund» för kunder på den gemensamma Spiris-appen (PR 3/5), direkt under
 * Fortnox-sektionen. Synlig bara när appen är konfigurerad och kunden ansluten (flow_spiris_contact_enabled); annars returnerar
 * sektionen '' och kortet är byte-identiskt med förut. Ingen Fortnox- eller flow-logik (payloaden är en egen kopia).
 *
 * - Kontakten laddas med flow_kontakt_get (tenant och bolagsfilter), aldrig ur POST. Inget tenantfält läses.
 * - Personnummer ur kontakten (maskerat används aldrig) skickas bara till Spiris som sökvillkor och som CorporateIdentityNumber
 *   på en ny kund. Det loggas och visas aldrig.
 * - Ett klick åt gången per kund och kontakt via en pending-rad i spiris_links (claim); andra klicket ser kopplingen eller «pågår».
 * - «Skapa faktura» (PR 4b): ett tomt FAKTURAUTKAST (customerinvoicedrafts) för den kopplade kunden; skapar aldrig kund, konverterar,
 *   skickar eller bokför aldrig. Samma lås-, nyss- och länkregler som Fortnox-ordern. (Jonathans Spiris-roll ger faktura men inte order.)
 */

const FLOW_SPIRIS_LINK_CUSTOMER = 'customer';
const FLOW_SPIRIS_LINK_INVOICE = 'invoice';
const FLOW_SPIRIS_LINK_INVOICE_LOCK = 'invoicelock';
const FLOW_SPIRIS_INVOICE_RECENT_SECONDS = 120;
const FLOW_SPIRIS_LINK_ERR_GENERIC = 'Spiris kunde inte skapa kunden just nu. Försök igen om en stund.';
const FLOW_SPIRIS_LINK_ERR_ACCESS = 'Spiris-kopplingen saknar behörighet för kunder. Koppla om Spiris.';
const FLOW_SPIRIS_LINK_ERR_PLAN = 'Ert Spiris-abonnemang saknar funktionen Integration.';
const FLOW_SPIRIS_LINK_ERR_RECONNECT = 'Spiris behöver kopplas om. Förnya kopplingen på Spiris-kortet.';
const FLOW_SPIRIS_LINK_ERR_REJECTED = 'Spiris avvisade uppgifterna. Kontrollera namn, e-post, organisationsnummer och adress på kontakten.';
const FLOW_SPIRIS_LINK_ERR_NOT_SAVED = 'Kopplingen kunde inte sparas; ett nytt klick hittar kunden.';
const FLOW_SPIRIS_INVOICE_ERR_GENERIC = 'Spiris kunde inte skapa fakturautkastet just nu. Försök igen om en stund.';
const FLOW_SPIRIS_INVOICE_ERR_ACCESS = 'Spiris-kopplingen saknar behörighet för fakturor. Koppla om Spiris.';
const FLOW_SPIRIS_INVOICE_ERR_CHANGED = 'Spiris-kopplingen ändrades. Ladda om sidan.';
const FLOW_SPIRIS_INVOICE_ERR_NOT_SAVED = 'Fakturautkastet skapades i Spiris men kunde inte sparas här. Klicka inte igen; kontrollera i Spiris.';

/** Sektionen visas och åtgärden är tillåten: appen konfigurerad (annars helt vilande) och kunden ansluten. */
function flow_spiris_contact_enabled(): bool
{
    return flow_spiris_app_mode() && flow_spiris_app_tokens_present();
}

/**
 * Länk-repot. Tabellen skapas av schemaregistret (flow_ensure_spiris_links); här bara lat och bara när schema_ddl tillåter
 * och förfrågan inte är en sidvisning (samma gate som Fortnox-länkarna), högst en gång per anslutning och förfrågan.
 */
function flow_spiris_link_repo(): ?FlowSpirisLinkRepository
{
    static $ensured = null;
    try {
        $store = flow_store();
        $pdo = method_exists($store, 'pdo') ? $store->pdo() : null;
        if (!$pdo instanceof PDO) {
            return null;
        }
        $ensured ??= new WeakMap();
        if (!isset($ensured[$pdo])) {
            $ensured[$pdo] = true;
            if (flow_schema_ddl_allowed() && !flow_schema_request_skips_ddl()) {
                flow_ensure_spiris_links($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            }
        }

        return new FlowSpirisLinkRepository($pdo);
    } catch (Throwable) {
        return null;
    }
}

/**
 * null = ingen koppling. Kastar RuntimeException när databasen inte går att läsa (det är inte «ingen koppling»).
 *
 * @return array{spiris_id: string, spiris_no: string, synced_at: string}|null
 */
function flow_spiris_link_get(string $kind, string $localId): ?array
{
    $repo = flow_spiris_link_repo();
    if ($repo === null) {
        throw new RuntimeException('Spiris-kopplingar går inte att läsa.');
    }
    try {
        return $repo->find(flow_tenant_id(), $kind, $localId, flow_spiris_app_connection_id());
    } catch (Throwable) {
        throw new RuntimeException('Spiris-kopplingar går inte att läsa.');
    }
}

/** $conn: samma anslutning som claim/release (id:t läses aldrig om här, det kan ha bytts under Spiris-anropet). */
function flow_spiris_link_put(string $kind, string $localId, string $conn, string $spirisId, string $spirisNo, ?string $now = null): bool
{
    $repo = flow_spiris_link_repo();
    if ($repo === null) {
        return false;
    }
    try {
        $repo->put(flow_tenant_id(), $kind, $localId, $conn, $spirisId, $spirisNo, $now ?? date('Y-m-d H:i:s'));

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Kontaktens uppgifter till Spiris (egen kopia av Fortnox-logiken). Kastar «Kontakten saknar namn.» före varje anrop.
 * Personnummer/orgnr är '' när det saknas eller är maskerat.
 *
 * @param array<string, mixed> $c
 * @return array{name:string,company:bool,idnr:string,email:string,phone:string,address:array<string,string>}
 */
function flow_spiris_contact_payload(array $c): array
{
    $owners = array_values(array_filter(is_array($c['owners'] ?? null) ? $c['owners'] : [], static fn ($o): bool => is_array($o)));
    $main = [];
    foreach ($owners as $o) {
        if (!empty($o['contact'])) {
            $main = $o;
            break;
        }
    }
    if ($main === []) {
        foreach ($owners as $o) {
            if (trim((string) ($o['name'] ?? '')) !== '') {
                $main = $o;
                break;
            }
        }
    }
    $name = trim((string) ($main['name'] ?? ''));
    if ($name === '') {
        throw new FlowSpirisContactException('Kontakten saknar namn.');
    }
    // Företag: bara orgnr. Privatperson: bara ägarens personnummer. Aldrig kontaktpersonens pnr för något som kan vara ett företag:
    // ett ifyllt orgnr på en kontakt som inte uttryckligen är en person (kind=person) är ett företag.
    $kind = (string) ($c['kind'] ?? '');
    $company = $kind === 'company' || ($kind !== 'person' && trim((string) ($c['orgnr'] ?? '')) !== '');
    $idnr = trim((string) ($company ? ($c['orgnr'] ?? '') : ($main['personnummer'] ?? '')));
    // Ett maskerat värde (••• eller *) är inget nummer: det används aldrig, och sökningen faller då tillbaka på e-post.
    if ($idnr !== '' && function_exists('flow_kontakt_pnr_is_masked') && flow_kontakt_pnr_is_masked($idnr)) {
        $idnr = '';
    }

    return [
        'name' => $name,
        'company' => $company,
        'idnr' => $idnr,
        'email' => function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($c) : trim((string) ($main['email'] ?? '')),
        'phone' => function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($c) : trim((string) ($main['phone'] ?? '')),
        'address' => ['gata' => trim((string) ($c['street'] ?? '')), 'postnr' => trim((string) ($c['postal_code'] ?? '')), 'ort' => trim((string) ($c['city'] ?? ''))],
    ];
}

/** Sektionen på kontaktkortet, samma uppbyggnad som Fortnox-sektionen. '' utan ansluten Spiris (kortet är då oförändrat). */
function flow_spiris_contact_section_html(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_spiris_contact_enabled()) {
        return '';
    }
    try {
        $link = flow_spiris_link_get(FLOW_SPIRIS_LINK_CUSTOMER, $cid);
    } catch (Throwable) {
        // Ett databasfel är inte «ingen koppling»: ingen knapp som kan skapa en dubblett.
        return '<article class="card"><h3 class="crm-section-title">Spiris</h3><div class="kt-card"><p class="hint">Kopplingen till Spiris kan inte läsas just nu.</p></div></article>';
    }
    $no = is_array($link) ? $link['spiris_no'] : '';
    if (!flow_spiris_number_ok($no)) {
        // Ingen kund än: «Skapa faktura» ritas inaktiv (kunden skapas aldrig tyst av fakturaknappen).
        $body = '<button class="btn" type="submit" form="kt-spiris-form">Skapa kund</button> <button class="btn" type="button" disabled>Skapa faktura</button>'
            . '<p class="hint">' . e(FLOW_SPIRIS_INVOICE_NEED_CUSTOMER) . '</p>';
    } else {
        try {
            $inv = flow_spiris_link_get(FLOW_SPIRIS_LINK_INVOICE, $cid);
        } catch (Throwable) {
            $inv = null; // bara en hint: saknas den visas ingen «Senaste fakturautkast»
        }
        $ref = is_array($inv) ? ($inv['spiris_no'] !== '' ? $inv['spiris_no'] : substr($inv['spiris_id'], 0, 8)) : ''; // utkast har ofta inget nummer
        $body = '<p class="hint">Kund i Spiris: nr ' . e($no) . '</p><button class="btn" type="submit" form="kt-spiris-faktura-form">Skapa faktura</button>'
            . '<p class="hint">Skapar ett utkast i Spiris. Inget bokförs eller skickas.</p>'
            . (flow_spiris_number_ok($ref) ? '<p class="hint">Senaste fakturautkast: ' . e($ref) . '</p>' : '');
    }

    return '<article class="card"><h3 class="crm-section-title">Spiris</h3><div class="kt-card">' . $body . '</div></article>';
}

/** Det egna formuläret (får inte nästlas i kt-form). Skrivs efter kt-form, bara när sektionen finns. */
function flow_spiris_contact_form_html(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_spiris_contact_enabled()) {
        return '';
    }

    $form = static fn (string $formId, string $action): string => '<form id="' . $formId . '" method="post" action="' . e(flow_url('index.php?p=kontakter')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . e($cid) . '"></form>';

    return $form('kt-spiris-form', 'kontakter.spiris_kund') . $form('kt-spiris-faktura-form', 'kontakter.spiris_faktura');
}

/**
 * Skript till kontaktkortets sparlogik (kt-form): «Skapa kund» och «Skapa faktura» skickas inte medan kortet har ändringar som inte är sparade, för
 * servern läser kontakten ur databasen och skulle annars arbeta på gamla uppgifter. Återanvänder kortets egen jämförelse
 * (readSnap mot saved). '' när sektionen inte finns (kortet är då byte-identiskt med förut).
 */
function flow_spiris_contact_guard_js(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_spiris_contact_enabled()) {
        return '';
    }

    return <<<'JS'
    ['kt-spiris-form', 'kt-spiris-faktura-form'].forEach(function (formId) {
      var spForm = document.getElementById(formId);
      if (!spForm) { return; }
      spForm.addEventListener('submit', function (event) {
        var now = readSnap();
        if (Object.keys(now).some(function (k) { return now[k] !== saved[k]; })) {
          event.preventDefault();
          ktSaveNote('Spara ändringarna på kontakten först.', true);
        }
      });
    });

JS;
}

/**
 * Läsbart svar för användaren: bara kända texter. Transporten har redan loggat status, ErrorCode och ErrorId; här loggas bara
 * klassen för allt annat. Aldrig meddelandetext, token, pnr eller nyckel.
 */
function flow_spiris_contact_error(Throwable $e): string
{
    if (!$e instanceof SpirisApiException) {
        flow_log_app_error('spiris', 'Spiris Skapa kund: ' . $e::class);

        return FLOW_SPIRIS_LINK_ERR_GENERIC;
    }

    return match ($e->reason) {
        'reconnect' => FLOW_SPIRIS_LINK_ERR_RECONNECT,
        'rate' => FLOW_SPIRIS_RATE_TEXT,
        'access' => FLOW_SPIRIS_LINK_ERR_ACCESS,
        'plan' => FLOW_SPIRIS_LINK_ERR_PLAN,
        'rejected' => FLOW_SPIRIS_LINK_ERR_REJECTED,
        default => FLOW_SPIRIS_LINK_ERR_GENERIC,
    };
}

/**
 * «Skapa kund»: hittar kundens Spiris-kund (id-nummer eller e-post, bara entydig träff) eller skapar den, och sparar kopplingen.
 * Ger kvittenstexten. Kastar InvalidArgumentException med läsbar text; inget Spiris-anrop och ingen databasskrivning görs före
 * alla kontroller. Ett klick åt gången: en pending-rad i spiris_links tas före anropet.
 */
function flow_spiris_contact_sync(string $id, ?SpirisAPI $api = null): string
{
    $id = trim($id);
    if ((function_exists('flow_demo_open_active') && flow_demo_open_active()) || !flow_spiris_contact_enabled()) {
        throw new InvalidArgumentException(FLOW_SPIRIS_APP_FLASH_NA);
    }
    $c = $id === '' || strlen($id) > 64 ? null : flow_kontakt_get($id);
    if (!is_array($c)) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $payload = flow_spiris_contact_payload($c);
    flow_spiris_contact_validate($payload); // före claim: ingen DB-skrivning och inget anrop vid ofullständig kontakt
    $repo = flow_spiris_link_repo();
    if ($repo === null) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    $tenant = flow_tenant_id();
    $conn = flow_spiris_app_connection_id();
    $ts = time();
    try {
        $claim = $repo->claim($tenant, FLOW_SPIRIS_LINK_CUSTOMER, $id, $conn, date('Y-m-d H:i:s', $ts), date('Y-m-d H:i:s', $ts - 300));
        $link = $claim === 'linked' ? $repo->find($tenant, FLOW_SPIRIS_LINK_CUSTOMER, $id, $conn) : null;
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    if (is_array($link) && flow_spiris_number_ok($link['spiris_no'])) {
        return 'Redan kopplad: kund ' . $link['spiris_no'] . '.';
    }
    if ($claim !== 'claimed') {
        throw new InvalidArgumentException('Kunden håller redan på att skapas. Vänta en stund.');
    }
    $saved = false;
    try {
        try {
            $r = ($api ?? new SpirisAPI())->upsertCustomerFromContact($payload);
        } catch (FlowSpirisContactException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($e::class === LogicException::class) {
                throw $e; // tyst läge under sammanslagning/import (exakt LogicException; InvalidArgumentException m.fl. ärver den men bär hjälpartexter)
            }
            // Allt annat (även InvalidArgumentException ur hjälpare) kan bära uppgifter: bara kända texter går vidare.
            throw new FlowSpirisContactException(flow_spiris_contact_error($e));
        }
        $saved = flow_spiris_link_put(FLOW_SPIRIS_LINK_CUSTOMER, $id, $conn, $r['id'], $r['number']);
        $text = $r['created'] ? 'Kund ' . $r['number'] . ' skapad i Spiris.' : 'Kopplad till befintlig kund ' . $r['number'] . ' i Spiris.';

        return $saved ? $text : $text . ' ' . FLOW_SPIRIS_LINK_ERR_NOT_SAVED;
    } finally {
        if (!$saved) {
            try {
                $repo->release($tenant, FLOW_SPIRIS_LINK_CUSTOMER, $id, $conn, date('Y-m-d H:i:s', $ts));
            } catch (Throwable) {
            }
        }
    }
}

/**
 * Läsbart svar för «Skapa faktura». Loggar bara klass, HTTP-status, ErrorCode och ErrorId; aldrig meddelandetext, token eller pnr.
 * Okända fel ger den allmänna texten. (403 och 400 på själva POST:en tolkas redan i createInvoiceDraft.)
 */
function flow_spiris_invoice_error(Throwable $e): string
{
    $api = $e instanceof SpirisApiException ? $e : null;
    flow_log_app_error('spiris', 'Spiris Skapa faktura: ' . $e::class . ' http=' . ($api->httpStatus ?? 0) . ' kod=' . ($api->errorCode ?? 0) . ' id=' . ($api->errorId ?? ''));

    return match ($api?->reason) {
        'reconnect' => FLOW_SPIRIS_LINK_ERR_RECONNECT,
        'rate' => FLOW_SPIRIS_RATE_TEXT,
        'access' => FLOW_SPIRIS_INVOICE_ERR_ACCESS, // bara kundläsningen hamnar här
        'plan' => FLOW_SPIRIS_LINK_ERR_PLAN,
        default => FLOW_SPIRIS_INVOICE_ERR_GENERIC,
    };
}

/**
 * «Skapa faktura»: ett fakturautkast (inga rader, ej bokfört eller skickat) för kontaktens kopplade Spiris-kund. Ger kvittenstexten.
 * Saknas kopplad kund (för den aktuella anslutningen) görs inget Spiris-anrop och ingen kund skapas. Ett klick åt gången via en
 * pending-rad (kind 'invoicelock'); senaste utkastet (kind 'invoice') yngre än 120 s ger «skapades nyss» utan anrop, äldre ger ett
 * nytt utkast och raden skrivs över. $now injiceras (unix-tid) för test.
 */
function flow_spiris_contact_invoice(string $id, ?SpirisAPI $api = null, ?int $now = null): string
{
    $id = trim($id);
    if ((function_exists('flow_demo_open_active') && flow_demo_open_active()) || !flow_spiris_contact_enabled()) {
        throw new InvalidArgumentException(FLOW_SPIRIS_APP_FLASH_NA);
    }
    $c = $id === '' || strlen($id) > 64 ? null : flow_kontakt_get($id);
    if (!is_array($c)) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    flow_spiris_contact_payload($c); // kastar «Kontakten saknar namn.» före anrop
    $repo = flow_spiris_link_repo();
    if ($repo === null) {
        throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
    }
    $tenant = flow_tenant_id();
    $conn = flow_spiris_app_connection_id();
    $ts = $now ?? time();
    try {
        $customer = $repo->find($tenant, FLOW_SPIRIS_LINK_CUSTOMER, $id, $conn);
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
    }
    if (!is_array($customer) || !flow_spiris_id_ok($customer['spiris_id']) || !flow_spiris_number_ok($customer['spiris_no'])) {
        throw new InvalidArgumentException(FLOW_SPIRIS_INVOICE_NEED_CUSTOMER);
    }
    try {
        $claim = $repo->claim($tenant, FLOW_SPIRIS_LINK_INVOICE_LOCK, $id, $conn, date('Y-m-d H:i:s', $ts), date('Y-m-d H:i:s', $ts - 300));
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    if ($claim !== 'claimed') {
        throw new InvalidArgumentException('Fakturautkastet håller redan på att skapas. Vänta en stund.');
    }
    $keepLock = false; // utkast skapat (eller utfallet okänt) men raden ej sparad: låset får bli inaktuellt (300 s)
    try {
        if (flow_spiris_app_connection_id(true) !== $conn) { // färsk läsning: cachen ser inte en omkoppling i en annan process
            throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_CHANGED); // inget HTTP-anrop
        }
        // Läses först efter claim: ett dubbelklick ser då utkastet som det första klicket just skrev.
        try {
            $last = $repo->find($tenant, FLOW_SPIRIS_LINK_INVOICE, $id, $conn);
        } catch (Throwable) {
            throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
        }
        if (is_array($last)) {
            $at = strtotime($last['synced_at']);
            if ($at !== false && $ts - $at < FLOW_SPIRIS_INVOICE_RECENT_SECONDS) {
                return 'Fakturautkast skapades nyss.';
            }
        }
        try {
            $r = ($api ?? new SpirisAPI())->createInvoiceDraft($customer['spiris_id']);
        } catch (FlowSpirisContactException $e) {
            $keepLock = $e->getMessage() === FLOW_SPIRIS_INVOICE_ERR_UNKNOWN; // okänt utfall: låset blir inaktuellt efter 300 s
            throw $e;
        } catch (Throwable $e) {
            if ($e::class === LogicException::class) {
                throw $e; // tyst läge under sammanslagning/import (exakt LogicException; InvalidArgumentException m.fl. bär hjälpartexter)
            }
            throw new FlowSpirisContactException(flow_spiris_invoice_error($e));
        }
        // Klockan injiceras bara i test; annars tiden efter Spiris-svaret (skapandet kan ta tid).
        if (!flow_spiris_link_put(FLOW_SPIRIS_LINK_INVOICE, $id, $conn, $r['id'], $r['number'], $now === null ? null : date('Y-m-d H:i:s', $ts))) {
            $keepLock = true;
            throw new FlowSpirisContactException(FLOW_SPIRIS_INVOICE_ERR_NOT_SAVED);
        }

        return 'Fakturautkast skapat i Spiris. Det är bara ett utkast: inget är bokfört eller skickat.';
    } finally {
        if (!$keepLock) {
            try {
                $repo->release($tenant, FLOW_SPIRIS_LINK_INVOICE_LOCK, $id, $conn, date('Y-m-d H:i:s', $ts)); // ägarlås: bara vår egen claim-tid
            } catch (Throwable) {
            }
        }
    }
}
