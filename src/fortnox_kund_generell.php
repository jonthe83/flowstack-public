<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fortnox_app_oauth.php';
require_once __DIR__ . '/fortnox_links/FortnoxLinkRepository.php';
require_once __DIR__ . '/fortnox/KundGenerell.php'; // FlowFortnoxContactException (texter som får visas för användaren)

/**
 * Kontaktkortet: sektionen «Fortnox» med «Skapa kund» för kunder på den gemensamma Fortnox-appen (PR 3/4).
 * Synlig bara när appvägen är på och kunden är ansluten (flow_fortnox_contact_enabled); annars returnerar sektionen ''
 * och kortet är byte-identiskt med förut (flow och alla utan fortnox-app.json). Ingen flow-logik.
 *
 * - Kontakten laddas med flow_kontakt_get (tenant och bolagsfilter), aldrig ur POST. Inget tenantfält läses.
 * - Personnummer ur kontakten (maskerat visas aldrig, ett maskerat värde används inte) skickas bara till Fortnox som
 *   sökvillkor och som OrganisationNumber på en ny kund, via FortnoxAPI('App'). Det loggas och visas aldrig.
 * - Ett klick åt gången per kund och kontakt via en pending-rad i fortnox_links (claim); andra klicket ser kopplingen eller «pågår».
 */

const FLOW_FORTNOX_LINK_CUSTOMER = 'customer';
const FLOW_FORTNOX_LINK_ORDER = 'order'; // senaste order per kontakt (fortnox_no = ordernummer)
const FLOW_FORTNOX_LINK_ORDER_LOCK = 'orderlock'; // pending-rad per kontakt; skild från 'order' så att ordernumret aldrig töms under ett pågående anrop
const FLOW_FORTNOX_ORDER_RECENT_SECONDS = 120;
const FLOW_FORTNOX_LINK_ERR_GENERIC = 'Fortnox kunde inte skapa kunden just nu. Försök igen om en stund.';
const FLOW_FORTNOX_LINK_ERR_SCOPE = 'Fortnox-kopplingen saknar behörighet för kunder. Förnya kopplingen på Fortnox-kortet.';
const FLOW_FORTNOX_LINK_ERR_TEST = 'Kontakten ser ut som testdata (testadress eller testnamn), så ingen kund skapades i Fortnox.';
const FLOW_FORTNOX_LINK_ERR_REJECTED = 'Fortnox avvisade uppgifterna. Kontrollera namn, e-post, organisationsnummer och adress på kontakten.';
const FLOW_FORTNOX_ORDER_ERR_GENERIC = 'Fortnox kunde inte skapa ordern just nu. Försök igen om en stund.';
const FLOW_FORTNOX_ORDER_ERR_REJECTED = 'Fortnox godtog inte ordern.';
const FLOW_FORTNOX_ORDER_ERR_CHANGED = 'Fortnox-kopplingen ändrades. Ladda om sidan.';
const FLOW_FORTNOX_ORDER_ERR_NOT_SAVED = 'Ordern skapades i Fortnox men kunde inte sparas här. Klicka inte igen; kontrollera ordern i Fortnox.';
const FLOW_FORTNOX_ORDER_ERR_SCOPE = 'Fortnox-kopplingen saknar behörighet för order. Förnya kopplingen på Fortnox-kortet.';
const FLOW_FORTNOX_ORDER_NEED_CUSTOMER = 'Skapa kund först.';
const FLOW_FORTNOX_LINK_ERR_RECONNECT = 'Fortnox behöver kopplas om. Förnya kopplingen på Fortnox-kortet.';

/** Sektionen visas och åtgärden är tillåten: appvägen på (aldrig flow/egen uppsättning) och kunden ansluten. */
function flow_fortnox_contact_enabled(): bool
{
    return flow_fortnox_app_mode() && flow_fortnox_app_tokens_present();
}

/**
 * Länk-repot. Tabellen skapas av schemaregistret (flow_ensure_fortnox_links); här bara lat och bara när schema_ddl tillåter
 * och förfrågan inte är en sidvisning (samma gate som flow_send_guard_ensure), högst en gång per anslutning och förfrågan.
 */
function flow_fortnox_link_repo(): ?FlowFortnoxLinkRepository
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
                flow_ensure_fortnox_links($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            }
        }

        return new FlowFortnoxLinkRepository($pdo);
    } catch (Throwable) {
        return null;
    }
}

/**
 * null = ingen koppling. Kastar RuntimeException när databasen inte går att läsa (det är inte «ingen koppling»).
 *
 * @return array{fortnox_no: string, synced_at: string}|null
 */
function flow_fortnox_link_get(string $kind, string $localId): ?array
{
    $repo = flow_fortnox_link_repo();
    if ($repo === null) {
        throw new RuntimeException('Fortnox-kopplingar går inte att läsa.');
    }
    try {
        return $repo->find(flow_tenant_id(), $kind, $localId, flow_fortnox_app_connection_id());
    } catch (Throwable) {
        throw new RuntimeException('Fortnox-kopplingar går inte att läsa.');
    }
}

/** $conn: samma anslutning som claim/release (id:t läses aldrig om här, det kan ha bytts under Fortnox-anropet). */
function flow_fortnox_link_put(string $kind, string $localId, string $conn, string $number, ?string $now = null): bool
{
    $repo = flow_fortnox_link_repo();
    if ($repo === null) {
        return false;
    }
    try {
        $repo->put(flow_tenant_id(), $kind, $localId, $conn, $number, $now ?? date('Y-m-d H:i:s')); // samma tidsformat som claim

        return true;
    } catch (Throwable) {
        return false;
    }
}

/** Fortnox-kundnummer är siffror och bokstäver; allt annat (som kunde ha kommit från ett svar) visas aldrig. */
function flow_fortnox_number_ok(string $number): bool
{
    return preg_match('/\A[0-9A-Za-z._-]{1,32}\z/', $number) === 1;
}

/**
 * Kontaktens uppgifter till Fortnox. Kastar «Kontakten saknar namn.» före varje anrop. Personnummer/orgnr är '' när det
 * saknas eller är maskerat.
 *
 * @param array<string, mixed> $c
 * @return array{name:string,company:bool,idnr:string,email:string,phone:string,address:array<string,string>}
 */
function flow_fortnox_contact_payload(array $c): array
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
        throw new FlowFortnoxContactException('Kontakten saknar namn.');
    }
    // Företag: bara orgnr. Privatperson: bara ägarens personnummer. Aldrig kontaktpersonens pnr för något som kan vara ett företag
    // (fel kund i Fortnox): ett ifyllt orgnr på en kontakt som inte uttryckligen är en person (kind=person) är ett företag.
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

/** Sektionen på kontaktkortet. '' utan koppling till Fortnox-appen (kortet är då oförändrat). Knappen hör till formuläret kt-fortnox-form. */
function flow_fortnox_contact_section_html(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_fortnox_contact_enabled()) {
        return '';
    }
    try {
        $link = flow_fortnox_link_get(FLOW_FORTNOX_LINK_CUSTOMER, $cid);
    } catch (Throwable) {
        // Ett databasfel är inte «ingen koppling»: ingen knapp som kan skapa en dubblett.
        return '<article class="card"><h3 class="crm-section-title">Fortnox</h3><div class="kt-card"><p class="hint">Kopplingen till Fortnox kan inte läsas just nu.</p></div></article>';
    }
    $no = is_array($link) ? $link['fortnox_no'] : '';
    if (!flow_fortnox_number_ok($no)) {
        // Ingen kund än: «Skapa order» ritas inaktiv (kunden skapas aldrig tyst av orderknappen).
        $body = '<button class="btn" type="submit" form="kt-fortnox-form">Skapa kund</button> <button class="btn" type="button" disabled>Skapa order</button>'
            . '<p class="hint">' . e(FLOW_FORTNOX_ORDER_NEED_CUSTOMER) . '</p>';
    } else {
        try {
            $order = flow_fortnox_link_get(FLOW_FORTNOX_LINK_ORDER, $cid);
        } catch (Throwable) {
            $order = null; // bara en hint: saknas den visas ingen «Senaste order»
        }
        $ono = is_array($order) ? $order['fortnox_no'] : '';
        $body = '<p class="hint">Kund i Fortnox: nr ' . e($no) . '</p><button class="btn" type="submit" form="kt-fortnox-order-form">Skapa order</button>'
            . (flow_fortnox_number_ok($ono) ? '<p class="hint">Senaste order: nr ' . e($ono) . '</p>' : '');
    }

    return '<article class="card"><h3 class="crm-section-title">Fortnox</h3><div class="kt-card">' . $body . '</div></article>';
}

/** Det egna formuläret (får inte nästlas i kt-form). Skrivs efter kt-form, bara när sektionen finns. */
function flow_fortnox_contact_form_html(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_fortnox_contact_enabled()) {
        return '';
    }

    $form = static fn (string $formId, string $action): string => '<form id="' . $formId . '" method="post" action="' . e(flow_url('index.php?p=kontakter')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . e($cid) . '"></form>';

    return $form('kt-fortnox-form', 'kontakter.fortnox_kund') . $form('kt-fortnox-order-form', 'kontakter.fortnox_order');
}

/**
 * Skript till kontaktkortets sparlogik (kt-form): «Skapa kund» och «Skapa order» skickas inte medan kortet har ändringar som inte är sparade, för
 * servern läser kontakten ur databasen och skulle annars arbeta på gamla uppgifter. Återanvänder kortets egen jämförelse
 * (readSnap mot saved). '' när sektionen inte finns (kortet är då byte-identiskt med förut).
 */
function flow_fortnox_contact_guard_js(?array $cur, string $cid): string
{
    if (!is_array($cur) || $cid === '' || !flow_fortnox_contact_enabled()) {
        return '';
    }

    return <<<'JS'
    ['kt-fortnox-form', 'kt-fortnox-order-form'].forEach(function (formId) {
      var fxForm = document.getElementById(formId);
      if (!fxForm) { return; }
      fxForm.addEventListener('submit', function (event) {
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
 * Läsbart svar för användaren. Loggen får klass, HTTP-status och Fortnox-kod, aldrig meddelandetexten: den kan innehålla
 * namn, e-post eller pnr som flow_fortnox_mask_log_text inte fångar (namn). Aldrig token, pnr eller nyckel.
 */
function flow_fortnox_contact_error(Throwable $e): string
{
    $status = $e instanceof FortnoxApiException ? $e->httpStatus : 0;
    $code = $e instanceof FortnoxApiException ? $e->fortnoxCode : 0;
    flow_log_app_error('fortnox', 'Fortnox Skapa kund: ' . $e::class . ' http=' . $status . ' kod=' . $code);
    if (function_exists('flow_fortnox_exception_is_missing_scope') && flow_fortnox_exception_is_missing_scope($e)) {
        return FLOW_FORTNOX_LINK_ERR_SCOPE;
    }
    if ($e->getMessage() === 'Fortnox behöver kopplas om') {
        return FLOW_FORTNOX_LINK_ERR_RECONNECT;
    }
    if ($e->getMessage() === 'Fortnox testfilter svalde skrivningen') {
        return FLOW_FORTNOX_LINK_ERR_TEST; // det delade testledsfiltret i request() svalde skrivningen
    }
    if ($status === 400 || $status === 422) {
        return FLOW_FORTNOX_LINK_ERR_REJECTED; // bara valideringsfel; 401/403/429 får den allmänna texten
    }

    return FLOW_FORTNOX_LINK_ERR_GENERIC;
}

/**
 * «Skapa kund»: hittar kundens Fortnox-kund (pnr/orgnr eller e-post) eller skapar den, och sparar kopplingen.
 * Ger kvittenstexten. Kastar InvalidArgumentException med läsbar text; Fortnox-anrop görs aldrig före alla kontroller.
 * Ett klick åt gången: en pending-rad i fortnox_links tas före anropet (inget anslutningsbundet lås, anslutningen kan bytas
 * under token-uppdateringen). Kontakter utan sökbart villkor (e-post eller pnr/orgnr) skapas aldrig, så ett nytt klick kan alltid
 * hitta en redan skapad kund.
 */
function flow_fortnox_contact_sync(string $id, ?FortnoxAPI $api = null): string
{
    $id = trim($id);
    if ((function_exists('flow_demo_open_active') && flow_demo_open_active()) || !flow_fortnox_contact_enabled()) {
        throw new InvalidArgumentException(FLOW_FORTNOX_APP_FLASH_NA);
    }
    $c = $id === '' || strlen($id) > 64 ? null : flow_kontakt_get($id);
    if (!is_array($c)) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $payload = flow_fortnox_contact_payload($c);
    // Kontakter utan sökbart villkor skapas aldrig (en tidigare skapad kund gick inte att hitta igen): nekas före claim, utan databasskrivning.
    $digits = strlen((string) preg_replace('/\D+/', '', $payload['idnr']));
    if ($payload['email'] === '' && !in_array($digits, [10, 12], true)) {
        throw new FlowFortnoxContactException('Kontakten behöver e-post eller person-/organisationsnummer innan kunden kan skapas i Fortnox.');
    }
    require_once __DIR__ . '/fortnox.php';
    $repo = flow_fortnox_link_repo();
    if ($repo === null) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    $tenant = flow_tenant_id();
    $conn = flow_fortnox_app_connection_id();
    $ts = time();
    try {
        $claim = $repo->claim($tenant, FLOW_FORTNOX_LINK_CUSTOMER, $id, $conn, date('Y-m-d H:i:s', $ts), date('Y-m-d H:i:s', $ts - 300));
        $link = $claim === 'linked' ? $repo->find($tenant, FLOW_FORTNOX_LINK_CUSTOMER, $id, $conn) : null;
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    if (is_array($link) && flow_fortnox_number_ok($link['fortnox_no'])) {
        return 'Redan kopplad: kund ' . $link['fortnox_no'] . '.';
    }
    if ($claim !== 'claimed') {
        throw new InvalidArgumentException('Kunden håller redan på att skapas. Vänta en stund.');
    }
    $saved = false;
    try {
        try {
            $r = ($api ?? new FortnoxAPI(FLOW_FORTNOX_APP_ACCOUNT))->upsertCustomerFromContact($payload);
        } catch (FlowFortnoxContactException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Allt annat (även InvalidArgumentException ur hjälpare) kan bära pnr eller orgnr: bara kända texter går vidare.
            throw new FlowFortnoxContactException(flow_fortnox_contact_error($e));
        }
        if (!flow_fortnox_number_ok($r['number'])) {
            throw new FlowFortnoxContactException(FLOW_FORTNOX_LINK_ERR_GENERIC);
        }
        $saved = flow_fortnox_link_put(FLOW_FORTNOX_LINK_CUSTOMER, $id, $conn, $r['number']);
        $text = $r['created'] ? 'Kund ' . $r['number'] . ' skapad i Fortnox.' : 'Kopplad till befintlig kund ' . $r['number'] . ' i Fortnox.';

        return $saved ? $text : $text . ' Kopplingen kunde inte sparas; ett nytt klick hittar kunden.';
    } finally {
        if (!$saved) {
            try {
                $repo->release($tenant, FLOW_FORTNOX_LINK_CUSTOMER, $id, $conn);
            } catch (Throwable) {
            }
        }
    }
}

/** Läsbart svar för «Skapa order». Samma loggregel som flow_fortnox_contact_error: klass, status och kod, aldrig meddelandetexten. */
function flow_fortnox_order_error(Throwable $e): string
{
    $status = $e instanceof FortnoxApiException ? $e->httpStatus : 0;
    $code = $e instanceof FortnoxApiException ? $e->fortnoxCode : 0;
    flow_log_app_error('fortnox', 'Fortnox Skapa order: ' . $e::class . ' http=' . $status . ' kod=' . $code);
    if ($status === 403 || (function_exists('flow_fortnox_exception_is_missing_scope') && flow_fortnox_exception_is_missing_scope($e))) {
        return FLOW_FORTNOX_ORDER_ERR_SCOPE;
    }
    if ($e->getMessage() === 'Fortnox behöver kopplas om') {
        return FLOW_FORTNOX_LINK_ERR_RECONNECT;
    }
    if ($e->getMessage() === 'Fortnox testfilter svalde skrivningen') {
        return FLOW_FORTNOX_LINK_ERR_TEST;
    }
    if ($status === 400 || $status === 422) {
        return FLOW_FORTNOX_ORDER_ERR_REJECTED; // egen text: kundtexten nämner namn, e-post, orgnr och adress
    }

    return FLOW_FORTNOX_ORDER_ERR_GENERIC;
}

/**
 * «Skapa order»: en tom Fortnox-order (kund, referens, kommentar) för kontaktens kopplade kund. Ger kvittenstexten.
 * Saknas kopplad kund (för den aktuella anslutningen) görs inget Fortnox-anrop och ingen kund skapas. Ett klick åt gången via
 * en pending-rad (kind 'orderlock'); senaste ordern (kind 'order') yngre än 120 s ger «skapades nyss» utan anrop, äldre ger en ny
 * order och raden skrivs över. $now injiceras (unix-tid) för test.
 */
function flow_fortnox_contact_order(string $id, ?FortnoxAPI $api = null, ?int $now = null): string
{
    $id = trim($id);
    if ((function_exists('flow_demo_open_active') && flow_demo_open_active()) || !flow_fortnox_contact_enabled()) {
        throw new InvalidArgumentException(FLOW_FORTNOX_APP_FLASH_NA);
    }
    $c = $id === '' || strlen($id) > 64 ? null : flow_kontakt_get($id);
    if (!is_array($c)) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $name = flow_fortnox_contact_payload($c)['name']; // kastar «Kontakten saknar namn.» före anrop
    require_once __DIR__ . '/fortnox.php';
    $repo = flow_fortnox_link_repo();
    if ($repo === null) {
        throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
    }
    $tenant = flow_tenant_id();
    $conn = flow_fortnox_app_connection_id();
    $ts = $now ?? time();
    try {
        $customer = $repo->find($tenant, FLOW_FORTNOX_LINK_CUSTOMER, $id, $conn);
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
    }
    if (!is_array($customer) || !flow_fortnox_number_ok($customer['fortnox_no'])) {
        throw new InvalidArgumentException(FLOW_FORTNOX_ORDER_NEED_CUSTOMER);
    }
    try {
        $claim = $repo->claim($tenant, FLOW_FORTNOX_LINK_ORDER_LOCK, $id, $conn, date('Y-m-d H:i:s', $ts), date('Y-m-d H:i:s', $ts - 300));
    } catch (Throwable) {
        throw new InvalidArgumentException('Kopplingen kan inte sparas just nu. Försök igen om en stund.');
    }
    if ($claim !== 'claimed') {
        throw new InvalidArgumentException('Ordern håller redan på att skapas. Vänta en stund.');
    }
    $keepLock = false; // order skapad men raden ej sparad: låset får bli inaktuellt (300 s), som contact_sync gör med $saved
    try {
        if (flow_fortnox_app_connection_id(true) !== $conn) { // färsk läsning: cachen ser inte en omkoppling i en annan process
            throw new FlowFortnoxContactException(FLOW_FORTNOX_ORDER_ERR_CHANGED); // anslutningen bytt sedan raden lästes: inget HTTP-anrop
        }
        // Läses först efter claim: ett dubbelklick ser då ordern som det första klicket just skrev.
        try {
            $last = $repo->find($tenant, FLOW_FORTNOX_LINK_ORDER, $id, $conn);
        } catch (Throwable) {
            throw new InvalidArgumentException('Kopplingen kan inte läsas just nu. Försök igen om en stund.');
        }
        if (is_array($last) && flow_fortnox_number_ok($last['fortnox_no'])) {
            $at = strtotime($last['synced_at']);
            if ($at !== false && $ts - $at < FLOW_FORTNOX_ORDER_RECENT_SECONDS) {
                return 'Order ' . $last['fortnox_no'] . ' skapades nyss.';
            }
        }
        try {
            $number = ($api ?? new FortnoxAPI(FLOW_FORTNOX_APP_ACCOUNT))->createEmptyOrder($customer['fortnox_no'], $name);
        } catch (FlowFortnoxContactException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FlowFortnoxContactException(flow_fortnox_order_error($e));
        }
        if (!flow_fortnox_number_ok($number)) {
            throw new FlowFortnoxContactException(FLOW_FORTNOX_ORDER_ERR_GENERIC);
        }
        // Klockan injiceras bara i test; annars tiden efter Fortnox-svaret (skapandet kan ta tid).
        if (!flow_fortnox_link_put(FLOW_FORTNOX_LINK_ORDER, $id, $conn, $number, $now === null ? null : date('Y-m-d H:i:s', $ts))) {
            $keepLock = true;
            throw new FlowFortnoxContactException(FLOW_FORTNOX_ORDER_ERR_NOT_SAVED);
        }

        return 'Order ' . $number . ' skapad i Fortnox.';
    } finally {
        if (!$keepLock) {
            try {
                $repo->release($tenant, FLOW_FORTNOX_LINK_ORDER_LOCK, $id, $conn);
            } catch (Throwable) {
            }
        }
    }
}
