<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundkod (kunder/<slug>/hooks.php) kopplas in via fasta krokar. Inga sidoeffekter vid include.
 *
 * - Registret kunder/registry.php mappar tenant => mappnamn. Okänd tenant: inga krokar.
 * - hooks.php laddas lat, först när en krok anropas, och bara för aktuell tenant (flow_tenant_id() slås upp vid varje anrop,
 *   eftersom cron växlar kund i samma process via flow_tenant_enter()).
 * - Kärnan vet bara kroknamnen nedan. Kroken returnerar callable eller värde; saknas den får anroparen sitt eget standardbeteende.
 * Inkopplade: menu_items (flow_nav_items i src/layout.php), dashboard_orders (Ordrar-kortet i Översikten, src/dashboard_stats.php), pages (flow_ext_page_route, anropas från index.php),
 * modules (kundkod som bootstrap laddar bara för kunden), webhooks och http_hooks (spärrar i hook.php, webshop-hook.php, api/omtago-lead.php),
 * fortnox_account_map (bolag => konto och app-id, ordrar_fortnox.php), fortnox_invoice_lines (flow_fortnox_invoice_lines),
 * templates (flow_ext_template: laddbox-texter, etapp 4d), catalog (kundens Sigen-prisfil, Solkampanj och menyn för begränsad roll) samt http_hooks['solkampanj.php'] (rotsidan).
 */

/**
 * De fasta krokpunkterna (kroknamn => vad kundkoden returnerar/gör).
 *
 * @return array<string, string>
 */
function flow_ext_hook_names(): array
{
    return [
        'menu_items' => 'Kundens egen meny (ersätter kärnans *stack-meny): [nyckel => [etikett, href]] i visningsordning, anropas med sidans slug.',
        'pages' => 'Egna sidor: [sid-slug (a-z och -) => callable, fil i kundmappen som ger sidans html, eller array]. Array: [\'handler\' => callable (kör sidan eller omdirigeringen och avslutar, via flow_ext_page_handler_route; ingen html-sida), \'render\' => callable(FlowStore $store, ?string $flash, ?string $error): void (ritar sidan och avslutar, via flow_ext_page_render i index.php), \'nav\' => \'links\' (menyval), \'company_url\' => callable(string $bolag): string (bolagsbyte), \'body_class\' => sträng (kroppsklass), \'app_js\' => true (app.js binder)]; nycklarna läses med flow_ext_page_meta. Callable/fil: bara GET/HEAD; okänd slug hanteras som förut.',
        'order_flow' => 'Markör (inkopplad, etapp 7d): kunden har egen orderkod. Utan kroken har kärnan ingen ordersida: ?p=ordrar går till appens start (Salestack är borttaget).',
        'order_custom_steps' => 'Extra steg i orderflödet: lista av [nyckel, etikett, callable].',
        'fortnox_account_map' => 'Kundens konto-/bolagskarta mot Fortnox (till exempel bolagsnycklar och artikelnummer).',
        'fortnox_invoice_lines' => 'Extra eller ändrade fakturarader, men bara formelraderna i flow_ordrar_fortnox_formula_order_rows (callable som tar raderna och ordern och returnerar raderna). Editorn, jämförelsen och radbygget i src/fortnox.php går inte via kroken.',
        'cron_jobs' => 'Kundunika bakgrundsjobb i ticken (inkopplad, etapp 6): [jobbnamn => [callable, budget, minSek, plats, grind]]. Plats plan (före resend) eller sen (standard, före utskick); se flow_tick_cron_jobs() i src/tick.php. Körs bara för den kunden; för kund ≠ 1 körs plats plan i flow_tick_tenant_jobs.',
        'templates' => 'Kundens mejl-, SMS- och offertmallar (seed och standardtexter): [nyckel => sträng|callable]. Inkopplade (etapp 4d): laddbox_bekraftelse_amne, laddbox_bekraftelse_brev, laddbox_bokning_hjalp, auto_text_fix (callable), offert_pdf_namn ([offertnyckel => filnamn]). Inkorgens autosvar (etapp 9): inkorg_quote_seed (callable som ger [mallnyckel => startmall]), inkorg_quote_fill (callable som fyller tomma mallar i svarsinställningarna), inkorg_intent_text (callable, Grok-instruktionens köpintresse-avsnitt), inkorg_rule_lines (callable, regelraderna på Regler-sidan), inkorg_seed (callable som tar lists|rules|tags|views|settings|menu och ger kundens startdata; menu är [vy-id => namn] i menyordning för vyerna som visas när rules.json först byggs, utan del den neutrala menyn; views_v3, v5 och v6 körs bara för kunder med den här kroken), inkorg_prompt_part (callable som tar en promptdel och ger Groks klassningsprompt kundens text eller null: product_field, offer_field, primary_field, buy_scope, lead_rules, product_rules, seller_scope, test_from, transfer_a, offer_rules, seller_names, transfer_b, area_text, test_markers, service_extra; utan krok eller del en neutral text utan produkt-, leverantörs- och regionord), inkorg_llm_products (lista med produktord Grok får sätta i fältet product; utan krok tom), inkorg_quote_labels ([mallnyckel => etikett] på Regler-sidan) och inkorg_product_labels ([produktnyckel => etikett] för Produkt → etikett). Mallnycklar och bolagsord (etapp 11d): inkorg_signature_keys ([person-id => mallnyckel]), inkorg_signature_rows, inkorg_company_labels, inkorg_dormant_company, inkorg_mailbox_labels, inkorg_prompt_names_rebook, inkorg_prompt_names_classify, inkorg_area_rule, inkorg_area_words (in och out, med orter) och inkorg_no_email_owner (callable). Ort och kända inkorgsbolag (inkorgsuppdelning steg 1): inkorg_place (callable som tar en del: text_is_region, text_is_postal, hay_is_region, address_has_region_postal, known_boxes, home_box, home_company, region_company, admin_uses_scan_ids, hs_default, postal_span, sol_block_message, keep_reminder_reason; utan krok ingen ort, inga Flow-bolag och inget solstopp). Avsändarregler (27/11): inkorg_sender_rules_seed (callable som ger tre listor lead, information och spam med domäner och adresser som en admin kan lägga in som regler på Regler; utan kroken visas inget). Inkorgens regler (etapp 11a): inkorg_rules (callable som tar en del och ger kundens värde: lead_owner_fallback [produkt => [person-id, namn]], branch_owner_fallback, unknown_owner, branch_sol_person, branch_kim_person, sol_pdf_sender_id (person-id vars e-post ger solofferten.pdf), answer_system (callable-argument: finns lärda svarsregler), sol_branch_signature; utan kroken ingen säljare och neutral svarsprompt) Källor och bolagsnamn (etapp 11b), också i inkorg_rules: phone_only_broker_re (regex-alternativ med leadförmedlarnas namn), own_company_name (callable som tar fold-text och kompakt namn och ger sant för kundens egna bolagsnamn), sol_calendar_mail_off_default (standard för «stäng av kalendermejl för sol» när inställningen saknas; saknas regeln är det av), lead_own_platforms (egna formulär och chattar, mall B), lead_not_bought_ids (käll-id som aldrig är köpta), lead_blob_needles (portalnamn i fritext) och lead_chat_marker (ord som visar en leadchatt). SMS-regler (etapp 9c): sms_job_types (lista jobbtyper med påminnelse-SMS), sms_skip (callable, bokningsraden → true hoppar över SMS) och sms_from (callable, bokningsraden → SureSMS-avsändare eller null). Kontakter och adressavläsning (etapp 9/14, kunder/flow/kontakt_hooks.php): kontakt_internal_addresses (lista egna kontorsadresser), kontakt_blocked_domains (callable, egna exempel- och kalkyldomäner), kontakt_brand_pattern (regex mot fold-text för bolagsnamn som inte är personer), kontakt_own_phones (callable, egna avsändarnummer), kontakt_region (callable, bolagsid → orter, postnummer och områden), kontakt_postal_towns (callable, postorter) och kontakt_postal_city_ranges (callable, postnummerområden → ort) samt address_region_text (callable som tar bolagsid och ger länen i Grok-frågan). Offert och Notiser (etapp 10e): offert_sol_template (callable som tar offertens opts, variant och hälsning och ger [subject, body]), offert_sol_mall_body (callable som tar variant och hälsning och ger brödtexten) och notiser_bokning_rader (markör: Notiser visar bokningsmallarna). Rader i Notiser och offerter (etapp 11j): notiser_bolag (callable, [bolagsid => etikett]; utan kroken inga bolagskort), notiser_filer (callable som tar keys, disk_name eller disk_path: kända bilagenycklar, PDF-/bildnamn och sökvägar), notiser_sol_rad (callable som tar variant och kärnans rad och ger solkortet med kundens id, namn, trigger och medalj), notiser_offert_trigger (callable: offer, bolag, kärnans text, kimOffer, live → triggertext) och offert_kopt_kalla (callable, gemen källa → sant när källan är en köpt lead). Strikta flöden och Fortnox-konto (etapp 11l): contacts_strict_flows ([flöde => [required, where]]) och fortnox_account_hint (bolagsnamn i felet om okänt konto). Saknas nyckeln använder kärnan sin neutrala standard (tomt, hela Sverige).',
        'catalog' => 'Kundens katalog: [nyckel => värde]. Inkopplade: omsattning_title (sträng: tooltip på omsättningskortet i Kontakter) och omsattning_labels ([hq => etikett, branch => etikett]: bolagsdelningen på kortet; utan dem neutral text och ingen delning), test_recipients (bolag => testmottagare när inloggningen saknar e-post och config saknar companies.<bolag>.test_recipient; flow_test_recipient), sigen_priser (sökväg till prisfilen), solkampanj (true), order_products ([laddbox|batteri|sol => visningsnamn]: orderprodukternas namn i det administrativa flödet, se af_purchase_product_labels; utan nyckel neutrala namn), sack (true: Hämtning av säck, sidan, åtgärden och länken), fullmakt_automatik (true: fullmaktsautomatik och nätbolagens fullmakter; webhook-prefixen seom. och ordrar.fullmakt_ samt POST-actions i Ordrar), foranmalan_pdf (true: föranmälan-PDF, e-signering, personalnedladdning och panel i Ordrar), lantmateriet (true: Lantmäteriet/ROT-uppslag, «Hämta fastighetsinfo igen», order.fastighet_*, order.find, allt nät mot Lantmäteriet samt kontakternas fastighetsuppslag och Lantmäteri-komplettering), hs_historik (true: det importerade mejlarkivet, bara läsning, och dess koppling till kontakter) och restricted_menu (callable, menyn för begränsad roll), company_menu_order (lista bolag-id i den ordning bolagsväljaren i menyn visar dem; bara bolag i katalogen visas; saknas används katalogens ordning), restricted_role (rollens namn), restricted_access (callable eller array: home, scripts, pages, aliases, entries, actions; vad rollen får öppna), companies (callable, standardbolag id => fält), people (callable, standardpersoner), company_aliases (äldre bolagsnamn => bolag-id), people_not_staff (person-id som inte är kontorspersonal) och admin_person_ids (person-id som är admin), company_legacy_ids (etapp 11m: bolag-id => lista äldre id som SQL-matchningen tar med), company_booking_bits (etapp 11m: bolag-id => text för bolagets bokning i vunnen-texten), company_defaults (etapp 11g: fält => standardvärde för signatur, kampanj- och offertavsändare), sender_company (bolag-id vars säljaradress flow_company_sender_email() ger utan argument), job_crew (jobbtyp => namn, arbetslag när ansvarsmatrisen saknar rader), book_who_by_kind (jobbtyp => bokningsnamn utanför Filial, reserv när ansvarsmatrisens Installation är tom), branch_laddbox_assignees (namn som får Filial-laddboxtid), person_name_fallback (person-id => namn när ansvarsmatrisen saknar raden), person_peers (person-id => [id, label] för den andra i ett par), staff_view_all_ids (person-id som ser all personal), responsibility_seed (startmatrisen), responsibility_regions (regionnyckel => etikett), responsibility_region_aliases (bolagsnamn => regionnyckel) och responsibility_fallback (region, id, products, company: reservperson) samt booking_rules (etapp 11h: company, crew_region, wednesday_names, wednesday_message, span_job, span_from), job_types (etapp 10c: kundens jobbtyper, tider och ledtider som src/job_types.php läser), order_custom_steps (etapp 9d: lista etiketter, startsteg i Salestacks orderflöde tills kunden sparat egna), tax_reduction (rut eller rot: ROT/RUT på fakturaunderlaget i Salestack, standard av) och tax_work_types ([jobbtyp => Fortnox HouseWorkType]; jobbtyp utan rad ger ingen reduktion). samt fortnox_repair_url (callable: URL till Fortnox-setupen för länkarna «laga här om trasig» och «Laga»; tom sträng = ingen länk).',
        'svarsregler' => 'Sökvägen (sträng) till kundens svarsregler, en PHP-fil som returnerar texten. Saknas kroken är svarsreglerna tomma.',
        'webhooks' => 'Kundunika webhook-action-prefix: [prefix => callable]. Kärnan släpper bara igenom prefix i flow_ext_webhook_prefixes() om kunden registrerat dem, annars 404.',
        'http_hooks' => 'Kundunika externa HTTP-ingångar: [sökväg => callable]. Sökvägar i flow_ext_http_hook_paths() kräver registrering, annars 404. Rotsidan solkampanj.php körs efter inloggning via sin post; saknas den ger skriptet 404.',
        'mail_company' => 'Bolag i systemmejl och utskick (etapp 10b): [del => callable] för default (standardbolag), alias (bolagsid ur text när bolagskatalogen saknas), identity (bolagets [email, name]), sender_domains (bolag => domäner), person_route (opts, From => personbrevlåda via Graph, eller null), direct_graph (bolag => Graph direkt vid deliver_direct), utskick_defaults ([from_email, from_name, postal]), transport (callable, «graph» ger Microsoft Graph för systemmejl; annars SES, src/mail_route.php) och sender_domain (callable, avsändardomän för systemmejl; annars kundens subdomän under flowstack.se) samt (etapp 11e) queue_region (bolag => region), queue_offer_stop (produktfamilj, region => stopptext eller tom), direct_person (opts, bolag => [error => text] när personbrevlådan är enda vägen, annars null), utskick_test_mail ([subject, html, text]), header_prefix (sträng, till exempel X-<KUND>-), utskick_products ([[etikett, nyckel]]), graph_mailboxes (bolag => brevlåda), graph_poll_skip (lista bolag vars brevlåda inte pollas) och quote_company, quote_fallback, quote_hold, quote_backup, owner_gate (offertavsändaren i src/graph_person.php; queue_region styr också offertavsändarens region). Saknas kroken används kundens egna bolag ur companies och inget Help Scout- eller personspår finns.',
        'esign' => 'Kundens delar av e-signeringen (etapp 7e): [namn => callable] för legacy_doc, default_title, display_title, party_key, card_address_fallback, brand_kicker, fullmakt_brand och contact_lines. Se src/esign_ext.php. Saknas kroken är e-signeringen helt neutral.',
        'feature_defaults' => 'Kundens standardvärden för feature.* (inkopplad, etapp 9c): [namn => bool]. Inkopplad: sms (SMS är ett betalt tillägg; utan kroken är det av). En rad feature.<namn> i tenant_settings, satt av plattformsadmin, vinner.',
        'modules' => 'Kundens egna kodfiler: lista av filnamn under kunder/<mapp>/ (till exempel solkoll.php). Bootstrap laddar dem på samma ställen som kärnfiler med samma namn, men bara för den kunden.',
        'dashboard_orders' => 'Kundens egen orderräkning för Ordrar-kortet i Översikten: callable(PDO $pdo): array{total:int,first:int,unbilled:int}|null (totalt öppna, i första skedet, borde vara klara men inte fakturerade). Bara läsning, tenant_id i frågan. Utan kroken visas inget Ordrar-kort.',
        'page_routes' => 'Kundens egna sidor med alla metoder (GET och POST): [sid-slug (a-z och -) => callable(string $page): void]. Anropas från index.php via flow_ext_page_route_any(). Callable skriver svaret och avslutar själv, eller returnerar utan utskrift. Inkopplad (Flowstack): kunder (Super Flow Admin, kunder/flowstack/).',
        'ovrigt_links' => 'Extra länkar i Övrigt: callable(): list<array{0:string,1:string,2:bool}> med [etikett, href, extern]. Kärnan tar med dem efter Användare; kundkoden gör sin egen behörighetskontroll. Inkopplad (Flowstack): Super Flow Admin för plattformsadmin.',
        'adminflode' => 'Kundens delar av den gemensamma Ordrar-kärnan (src/adminflode): [namn => Closure|värde]. Giltiga namn: af_ordrar_part_names() i src/adminflode/ordrar_parts.php. Saknas kroken eller namnet används kärnans standard.',
        'quote_outbox_rules' => 'Kundens regler för offertkön (array med valfria nycklar): hold_repeated_aborts (callable(): int, antal rader som hålls efter upprepade transportfel) och held_note (sträng, notis på tråden när en offertrad hålls). Saknas kroken eller nyckeln gäller kärnans standard: transportfel stannar i retry och notisen är «offert behöver manuellt utskick – kontrollera Skickat».',
        'kontakt_modules' => 'Kundens egna moduler på kontaktkortet och i Global Sök: [nyckel => [\'label\' => sträng, \'counts\' => callable(PDO $pdo, array $ids): array (contact_id => antal), \'rows\' => callable(PDO $pdo, string $contactId, int $cap): array{total:int,rows:list<row>}]]. Raderna skapas med flow_kontakt_module_row(). Kärnans nycklar (inkorg, paminnelse, kalender, order, fullmakt, utskick, offertko) vinner; fel i en kundmodul ger 0 eller tom för just den modulen. Saknas kroken finns bara kärnans moduler.',
        'users_responsibility' => 'Produktansvarsrutnätet på Användare (Personer): [intro => callable(): string, matrix => callable(): string, grid => callable(array $personensRegler): string, cell => callable(): void (POST user.responsibility.cell, avslutar själv)]. Saknas kroken ritas ingen matris, ingen ingress och inga cellrutor, och cellsparandet ger 400 «Okänd åtgärd.».',
    ];
}

/**
 * Registret tenant => mappnamn. Läses lat och bara en gång per process (filen har inga sidoeffekter).
 *
 * @return array<int, string>
 */
function flow_ext_registry(): array
{
    static $registry = null;
    if ($registry === null) {
        $file = __DIR__ . '/../kunder/registry.php';
        $registry = [];
        $raw = is_file($file) ? require $file : [];
        if (is_array($raw)) {
            foreach ($raw as $tenant => $slug) {
                if (is_int($tenant) && $tenant >= 1 && is_string($slug) && preg_match('/^[a-z0-9_]+$/', $slug) === 1) {
                    $registry[$tenant] = $slug;
                }
            }
        }
    }

    return $registry;
}

/** Mappnamnet för tenant (standard: aktuell tenant), eller null om kunden saknar kundkod. */
function flow_ext_slug(?int $tenant = null): ?string
{
    if ($tenant === null) {
        $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
    }

    return flow_ext_registry()[$tenant] ?? null;
}

/**
 * Krokarna för aktuell tenant, [kroknamn => callable|värde]. Laddar hooks.php första gången den tenantens krok behövs.
 *
 * @return array<string, mixed>
 */
function flow_ext_hooks(): array
{
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
    $memo = $GLOBALS['_FLOW_EXT_MEMO'] ?? null;
    if (is_array($memo) && $memo[0] === $tenant) {
        return $memo[1];
    }
    $hooks = flow_ext_hooks_for($tenant);
    $GLOBALS['_FLOW_EXT_MEMO'] = [$tenant, $hooks];

    return $hooks;
}

/**
 * Krokarna för en namngiven tenant, utan att byta aktuell tenant och utan att röra memot. Okänd tenant eller tenant utan kundmapp: [].
 *
 * @return array<string, mixed>
 */
function flow_ext_hooks_for(int $tenant): array
{
    $slug = flow_ext_slug($tenant);
    if ($slug === null) {
        return [];
    }
    $file = __DIR__ . '/../kunder/' . $slug . '/hooks.php';
    // Filen (som kan deklarera funktioner) ingår en gång per process; innehållet delas mellan tenantbyten.
    if (!array_key_exists($slug, $GLOBALS['_FLOW_EXT_FILES'] ?? [])) {
        $loaded = is_file($file) ? require $file : [];
        $GLOBALS['_FLOW_EXT_FILES'][$slug] = is_array($loaded) ? $loaded : [];
    }
    $hooks = $GLOBALS['_FLOW_EXT_FILES'][$slug];
    $unknown = array_diff(array_keys($hooks), array_keys(flow_ext_hook_names()));
    if ($unknown !== []) {
        throw new LogicException('Okänd krok i kunder/' . $slug . '/hooks.php: ' . implode(', ', $unknown));
    }

    return $hooks;
}

/** Sant när den namngivna tenanten registrerat kroken (utan att byta aktuell tenant). */
function flow_ext_has_for(int $tenant, string $hook): bool
{
    flow_ext_hook_check($hook);

    return array_key_exists($hook, flow_ext_hooks_for($tenant));
}

/**
 * Kundens varumärke ur kunder/<mapp>/brand.php (array: name, short, title, logo, domain_label), eller null. Filen har inga sidoeffekter
 * och slås upp för den namngivna kunden, inte bara aktuell tenant (inbjudningsmejl går från en annan kunds förfrågan).
 *
 * @return array<string,mixed>|null
 */
function flow_ext_brand(int $tenant): ?array
{
    $slug = flow_ext_slug($tenant);
    $file = $slug === null ? '' : __DIR__ . '/../kunder/' . $slug . '/brand.php';
    $raw = $file !== '' && is_file($file) ? require $file : null;

    return is_array($raw) ? $raw : null;
}

/** Sant när aktuell kunds katalog (krok `catalog`) har nyckeln. Kunden utan katalog får falskt. */
function flow_ext_catalog_has(string $key): bool
{
    $catalog = flow_ext('catalog');

    return is_array($catalog) && !empty($catalog[$key]);
}

/** Kundens mall (krok `templates`) för nyckeln, eller null när kunden saknar den (kärnan använder då sin neutrala standard). */
function flow_ext_template(string $key): mixed
{
    $templates = flow_ext('templates');

    return is_array($templates) ? ($templates[$key] ?? null) : null;
}

/** Del av mallnyckeln inkorg_place, eller null när kunden saknar den (kärnan gör då inget ort- eller Flow-bolagsval). */
function flow_ext_inkorg_place(string $part, mixed ...$args): mixed
{
    $fn = flow_ext_template('inkorg_place');

    return is_callable($fn) ? $fn($part, ...$args) : null;
}

/** Del av kundens krok mail_company, anropad med $args, eller null när kunden saknar kroken eller delen (kärnan använder då sin neutrala standard). */
function flow_ext_mail_part(string $part, mixed ...$args): mixed
{
    $ext = flow_ext('mail_company');
    $fn = is_array($ext) ? ($ext[$part] ?? null) : null;

    return is_callable($fn) ? $fn(...$args) : null;
}

/** Prefix för utskickens rubriker (Campaign, Recipient): kundens (Flow: X-FLOW-) eller neutralt X-. */
function flow_ext_header_prefix(): string
{
    $p = flow_ext_mail_part('header_prefix');

    return is_string($p) && preg_match('/^X-[A-Za-z0-9]+-$/', $p) === 1 ? $p : 'X-';
}

/** Referensrubriken för ett utskick: kundens prefix + Ref (Flow: X-FLOW-Ref). */
function flow_ext_ref_header(string $ref): array
{
    return ['name' => flow_ext_header_prefix() . 'Ref', 'value' => $ref];
}

/** Sant när något av rubrikerna bär referensen. Godtar kundens namn och X-FLOW-Ref (mejl skickade före rubriken byttes). */
function flow_ext_ref_header_match(array $headers, string $ref): bool
{
    $names = [flow_ext_header_prefix() . 'Ref', 'X-FLOW-Ref'];
    foreach ($headers as $h) {
        if (in_array(strtolower((string) ($h['name'] ?? '')), array_map('strtolower', $names), true)
            && trim((string) ($h['value'] ?? '')) === $ref) {
            return true;
        }
    }

    return false;
}

function flow_ext_has(string $hook): bool
{
    flow_ext_hook_check($hook);

    return array_key_exists($hook, flow_ext_hooks());
}

/**
 * Anropar aktuell kunds krok. Callable anropas med $args, annat värde returneras som det är.
 * Saknas kroken (okänd tenant eller kunden har den inte) returneras null.
 */
function flow_ext(string $hook, mixed ...$args): mixed
{
    flow_ext_hook_check($hook);
    $hooks = flow_ext_hooks();
    if (!array_key_exists($hook, $hooks)) {
        return null;
    }

    return is_callable($hooks[$hook]) ? $hooks[$hook](...$args) : $hooks[$hook];
}

function flow_ext_hook_check(string $hook): void
{
    if (!array_key_exists($hook, flow_ext_hook_names())) {
        throw new InvalidArgumentException('Okänd krok: ' . $hook);
    }
}

/**
 * Läser in en kundfil (kunder/<mapp>/<fil>) för varje registrerad kund som har den. Bara funktionsdeklarationer, inga
 * sidoeffekter. Alla registrerade kunder läses in, inte bara aktuell tenant: cron växlar kund i samma process och
 * require_once körs en gång. Vad en tenant får använda styr kundkodens egna kontroll mot kroken catalog.
 * Bootstrap-listorna anger sådana filer som 'kunder:<fil>'.
 */
function flow_ext_require(string $file): void
{
    // Filnamn, eller en sökväg under kundmappen (a-z, 0-9, _ och ett snedstreck per nivå; aldrig ..).
    if (preg_match('/^(?:[a-z0-9_]+\/)*[A-Za-z0-9_]+\.php$/', $file) !== 1) {
        throw new InvalidArgumentException('Ogiltig kundfil: ' . $file);
    }
    foreach (array_unique(array_values(flow_ext_registry())) as $slug) {
        $path = __DIR__ . '/../kunder/' . $slug . '/' . $file;
        if (is_file($path)) {
            require_once $path;
        }
    }
}

/** Anropas vid tenantbyte (flow_tenant_switch_reset): en kund får aldrig se förra kundens krokar. */
function flow_ext_reset(): void
{
    unset($GLOBALS['_FLOW_EXT_MEMO'], $GLOBALS['_FLOW_EXT_FLUSHED']);
}

/**
 * Html för en sida kundkoden registrerat i kroken pages, eller null (okänd slug, fel kund eller ogiltig post).
 * Posten är en callable eller en fil under kunder/<mapp>/ (relativ sökväg) som returnerar html.
 */
function flow_ext_page_body(string $page): ?string
{
    if (preg_match('/^[a-z-]+$/', $page) !== 1) {
        return null;
    }
    $pages = flow_ext('pages');
    if (!is_array($pages) || !isset($pages[$page])) {
        return null;
    }
    $entry = $pages[$page];
    if (is_array($entry)) {
        return null; // array-post: sidan körs av flow_ext_page_handler_route, inte som html-kropp
    }
    if (is_string($entry) && !is_callable($entry)) {
        $base = realpath(__DIR__ . '/../kunder/' . (string) flow_ext_slug());
        $file = $base === false ? false : realpath($base . '/' . $entry);
        if ($file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) {
            return null;
        }
        $entry = static fn (): mixed => require $file;
    }
    $body = is_callable($entry) ? $entry() : null;

    return is_string($body) ? $body : null;
}

/**
 * Laddar kundens kodfil $name (kunder/<mapp>/<name>) om aktuell tenant registrerat den i kroken `modules`.
 * Annan tenant, okänt namn eller saknad fil: falskt och ingenting laddas. Namnet är bara ett filnamn (a-z, 0-9, _).
 * Är tenant ännu inte bestämd (tenantläge, före inloggning eller tokenval) bokförs namnet och laddas av flow_ext_flush_modules().
 */
function flow_ext_require_module(string $name): bool
{
    if (preg_match('/^[a-z0-9_]+\.php$/', $name) !== 1) {
        return false;
    }
    if (!flow_ext_tenant_known()) {
        $GLOBALS['_FLOW_EXT_PENDING'][$name] = true;

        return false;
    }
    if (!flow_ext_module_active($name)) {
        $GLOBALS['_FLOW_EXT_PENDING'][$name] = true; // en Flow-tenant som väljs senare i samma process (cron) ska ändå få filen

        return false;
    }
    $file = __DIR__ . '/../kunder/' . (string) flow_ext_slug() . '/' . $name;
    if (!is_file($file)) {
        return false;
    }
    require_once $file;

    return true;
}

/**
 * Skal i src/ för en fil under en kundmodul (t.ex. webshop/WebshopRepository.php hör till modulen webshop.php): laddar
 * kunder/<mapp>/<fil> bara när aktuell tenant registrerat $module i kroken `modules`. Annars bokförs modulen och inget laddas.
 */
function flow_ext_require_module_file(string $file, string $module): bool
{
    if (preg_match('/^(?:[a-z0-9_]+\/)*[A-Za-z0-9_]+\.php$/', $file) !== 1 || preg_match('/^[a-z0-9_]+\.php$/', $module) !== 1) {
        return false;
    }
    if (!flow_ext_tenant_known() || !flow_ext_module_active($module)) {
        $GLOBALS['_FLOW_EXT_PENDING'][$module] = true;

        return false;
    }
    $path = __DIR__ . '/../kunder/' . (string) flow_ext_slug() . '/' . $file;
    if (!is_file($path)) {
        return false;
    }
    require_once $path;

    return true;
}

/**
 * Laddar bokförda kodfiler när tenant är bestämd (efter tenantvalet i flow_boot_store(), i flow_tenant_enter() och i webbingångarna).
 * Bara de som faktiskt laddades tas bort ur listan; ett namn som inte gäller aktuell tenant ligger kvar för nästa tenant i samma process.
 */
function flow_ext_flush_modules(): void
{
    static $running = false;
    $pending = array_keys($GLOBALS['_FLOW_EXT_PENDING'] ?? []);
    if ($running || $pending === [] || !flow_ext_tenant_known()) {
        return; // $running: flow_ext() -> flow_tenant_id() -> flush, samma körning är redan igång
    }
    // Samma tenant, samma krokar och samma bokförda namn som förra körningen ger inget nytt: hoppa över (annars går varje flow_tenant_id() igenom hela listan).
    $key = flow_ext_flush_key($pending);
    if ($key !== null && ($GLOBALS['_FLOW_EXT_FLUSHED'] ?? null) === $key) {
        return;
    }
    $running = true;
    try {
        unset($GLOBALS['_FLOW_EXT_PENDING']);
        foreach ($pending as $name) {
            if (!flow_ext_require_module((string) $name)) {
                $GLOBALS['_FLOW_EXT_PENDING'][(string) $name] = true;
            }
        }
    } finally {
        $running = false;
    }
    $GLOBALS['_FLOW_EXT_FLUSHED'] = flow_ext_flush_key(array_keys($GLOBALS['_FLOW_EXT_PENDING'] ?? []));
}

/** Nyckel för vad flush beror på (tenantvalet, krokarna i minnet, bokförda namn), eller null när krokarna inte är inlästa än. */
function flow_ext_flush_key(array $pending): ?array
{
    $memo = $GLOBALS['_FLOW_EXT_MEMO'] ?? null;
    if (!is_array($memo)) {
        return null;
    }

    return [$memo, $GLOBALS['_FLOW_TENANT_ENTERED'] ?? null, $GLOBALS['_FLOW_TENANT_LOGIN'] ?? null, $GLOBALS['_FLOW_TENANT_RESOLVED'] ?? null,
        !empty($GLOBALS['_FLOW_EXT_TENANT_ASSUME']), $pending];
}

/** Sant när $name är en kodfil som någon kunds mapp (kunder/<mapp>/) har; annars är det en kärnfil. */
function flow_ext_is_customer_file(string $name): bool
{
    if (preg_match('/^[a-z0-9_]+\.php$/', $name) !== 1) {
        return false;
    }
    foreach (array_unique(flow_ext_registry()) as $slug) {
        if (is_file(__DIR__ . '/../kunder/' . $slug . '/' . $name)) {
            return true;
        }
    }

    return false;
}

/** Sant när aktuell tenant kan slås upp utan att välja den för tidigt: tenantläget är av, eller valet är gjort. */
function flow_ext_tenant_known(): bool
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode() || !empty($GLOBALS['_FLOW_EXT_TENANT_ASSUME'])) {
        return true; // _FLOW_EXT_TENANT_ASSUME: valet gick inte att göra (api/omtago-lead.php), samma standardkund som förut
    }

    return isset($GLOBALS['_FLOW_TENANT_RESOLVED']) || isset($GLOBALS['_FLOW_TENANT_ENTERED']) || isset($GLOBALS['_FLOW_TENANT_LOGIN']);
}

/** Sant när aktuell tenant registrerat kodfilen i kroken `modules`. */
function flow_ext_module_active(string $name): bool
{
    $modules = flow_ext('modules');

    return is_array($modules) && in_array($name, $modules, true);
}

/** Visar kundens egen sida (GET/HEAD) och avslutar. Annars tyst retur: samma flöde och 404 som för vilken okänd sida som helst. */
function flow_ext_page_route(string $page): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        return;
    }
    $body = flow_ext_page_body($page);
    if ($body === null) {
        return;
    }
    header('Cache-Control: no-store');
    flow_layout(ucfirst($page) . ' · Flowstack', $page, $body);
    exit;
}

/** Array-posten i kroken pages för sidan (handler, nav, company_url, body_class, app_js), eller null för okänd sida och fel kund. */
function flow_ext_page_entry(string $page): ?array
{
    if (preg_match('/^[a-z-]+$/', $page) !== 1) {
        return null;
    }
    $pages = flow_ext('pages');
    $entry = is_array($pages) ? ($pages[$page] ?? null) : null;

    return is_array($entry) ? $entry : null;
}

/** Kör sidans handler (array-posten) och avslutar. Saknas array-post eller handler görs inget (samma flöde som för okänd sida). */
function flow_ext_page_handler_route(string $page): void
{
    $entry = flow_ext_page_entry($page);
    if ($entry === null || !is_callable($entry['handler'] ?? null)) {
        return;
    }
    $entry['handler']();
    exit;
}

/** Värdet för nyckeln i sidans array-post (nav, company_url, body_class, app_js), eller null när posten eller nyckeln saknas. */
function flow_ext_page_meta(string $page, string $key): mixed
{
    $entry = flow_ext_page_entry($page);

    return $entry === null ? null : ($entry[$key] ?? null);
}

/**
 * Ritar kundens egen sida (posten i kroken pages med nyckeln render, callable som ritar och avslutar själv). Returnerar falskt
 * när kunden saknar sidan (okänd slug, fel kund eller ingen render), så att anroparen fortsätter som förut.
 */
function flow_ext_page_render(string $page, mixed ...$args): bool
{
    $entry = flow_ext_page_entry($page);
    if ($entry === null || !is_callable($entry['render'] ?? null)) {
        return false;
    }
    $entry['render'](...$args);

    return true;
}

/**
 * Kör kundens egen sidroutning (krok page_routes) för $page. Callable ansvarar själv för svaret och avslutningen.
 * Saknas posten (okänd slug, annan kund) returneras tyst, så att anroparen fortsätter som förut.
 */
function flow_ext_page_route_any(string $page): void
{
    if (preg_match('/^[a-z-]+$/', $page) !== 1) {
        return;
    }
    $routes = flow_ext('page_routes');
    if (is_array($routes) && isset($routes[$page]) && is_callable($routes[$page])) {
        $routes[$page]($page);
    }
}

/**
 * Webhook-action-prefix som bara en kund med kroken `webhooks` får använda. Övriga actions berörs inte.
 *
 * @return list<string>
 */
function flow_ext_webhook_prefixes(): array
{
    return ['omtago.', 'wix.', 'solkampanj.', 'webshop.', 'foranmalan_pdf.', 'seom.', 'ordrar.fullmakt_', 'ordrar.branch_alp_', 'ordrar.seom_esign_'];
}

/**
 * POST-actions i appen (index.php) som bara en kund med katalognyckeln `fullmakt_automatik` får använda (etapp 7b).
 *
 * @return list<string>
 */
function flow_ext_post_actions_fullmakt(): array
{
    return ['ordrar.fullmakt_ny', 'ordrar.fullmakt_resend', 'ordrar.seom_customer_send', 'ordrar.branch_alp_send', 'ordrar.branch_alp_mail_resend', 'ordrar.seom_esign_create', 'ordrar.seom_esign_send', 'ordrar.seom_esign_test', 'ordrar.seom_esign_test_send', 'ordrar.seom_esign_test_discard'];
}

/** Falskt när POST-actionen är kundunik och aktuell tenant saknar katalognyckeln (anroparen svarar «Okänd åtgärd.»). */
function flow_ext_post_action_allowed(string $action): bool
{
    if (str_starts_with($action, 'inkop.')) {
        return flow_ext_catalog_has('inkop'); // Inköpsmallarna (etapp 8c) finns bara för en kund med katalognyckeln inkop
    }

    if (str_starts_with($action, 'purchase.') || str_starts_with($action, 'ordrar.')) {
        if (!flow_ext_module_active('purchase.php')) { // Inköpsflödet och Ordrar (etapp 11f) finns bara för en kund med modulen purchase.php
            return false;
        }
    }

    return !in_array($action, flow_ext_post_actions_fullmakt(), true) || flow_ext_catalog_has('fullmakt_automatik');
}

/** Externa ingångar (sökväg från webbroten) som bara en kund med kroken `http_hooks` får använda. */
function flow_ext_http_hook_paths(): array
{
    return ['webshop-hook.php', 'api/omtago-lead.php', 'kalkyl.php', 'swish-payout-callback.php'];
}

/** Falskt när actionen har ett kundunikt prefix som aktuell tenant inte registrerat (anroparen svarar 404). */
function flow_ext_webhook_allowed(string $action): bool
{
    foreach (flow_ext_webhook_prefixes() as $prefix) {
        if (str_starts_with($action, $prefix)) {
            $reg = flow_ext('webhooks');

            return is_array($reg) && array_key_exists($prefix, $reg);
        }
    }

    return true;
}

/** Falskt när ingången är kundunik och aktuell tenant inte registrerat den i `http_hooks`. */
function flow_ext_http_hook_allowed(string $path): bool
{
    if (!in_array($path, flow_ext_http_hook_paths(), true)) {
        return true;
    }
    $reg = flow_ext('http_hooks');

    return is_array($reg) && array_key_exists($path, $reg);
}

/** 404 för en kundunik ingång som kunden inte har. Samma svar som en okänd action. */
function flow_ext_not_found(): never
{
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Okänd åtgärd.'], JSON_UNESCAPED_UNICODE);
    exit;
}
