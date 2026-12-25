<?php

declare(strict_types=1);

const FLOW_ROOT = __DIR__ . '/..';
const FLOW_TZ = 'Europe/Stockholm';
const FLOW_REMINDER_TAGS = ['vunnen', 'förlorad', 'släpp', 'admin'];

require_once __DIR__ . '/memory_limit.php';
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    // Bara webben: CLI och tester väljer sin egen gräns.
    flow_raise_memory_limit('256M');
}
require_once __DIR__ . '/deploy_guard.php';
flow_deploy_guard();
$flowBookingPorts = getenv('FLOW_BOOKING_INTEGRATIONS');
if ($flowBookingPorts !== 'off' && $flowBookingPorts !== 'test') {
    $GLOBALS['_FLOW_BOOKING_PORTS_LIVE'] = true;
}
unset($flowBookingPorts);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
if (function_exists('flow_isolation_require_startup')) {
    flow_isolation_require_startup();
}
require_once __DIR__ . '/demo_open.php';
require_once __DIR__ . '/host_handoff.php';
require_once __DIR__ . '/sfa_logga_in.php';
require_once __DIR__ . '/brand_icons.php';
require_once __DIR__ . '/app_settings.php';
require_once __DIR__ . '/flow_ext.php';
require_once __DIR__ . '/job_types.php';
require_once __DIR__ . '/system_disk.php';

/**
 * Hela den gamla listan, i samma ordning. CLI, tick, cron och tunga sidor
 * (Påminnelser, Kalender, Ordrar, Inkorg, Kontakter) laddar den oförändrat
 * så HTML och beteende stannar. Lätta sidor laddar bara kärnan plus sin grupp.
 *
 * @return list<string>
 */
function flow_bootstrap_legacy_files(): array
{
    return [
        'normalize.php',
        'search/flow_search_norm.php',
        'db.php',
        'log_store.php',
        'test_lead.php',
        'people.php',
        'user_responsibility.php',
        'store.php',
        'datastore.php',
        'remain_sql.php',
        'security.php',
        'agent_api_ellevio_fullmakt_webhook.php',
        'webhooks.php',
        'reminders.php',
        'sms.php',
        'bookings.php',
        'filters.php',
        'offert_mall.php',
        'system_mail.php',
        'offert.php',
        'kunder:sigen.php',
        'purchase.php',
        'ordrar.php',
        'kontakter.php',
        'sack_search.php',
        'reminder_admin.php',
        'fastighet_refresh.php',
        'contacts_sole.php',
        'snapshots.php',
        'address_extract.php',
        'ellevio_fullmakt.php',
        'seom_fullmakt.php',
        'foranmalan_pdf.php',
        'solkoll.php',
        'inkop.php',
        'links.php',
        'notiser.php',
        'notes.php',
        'bugg.php',
        'inkorg.php', 'inkorg_spam_precheck.php',
        'inkorg_graph.php',
        'inkorg_outbound.php',
        'inkorg_rebook.php',
        'inkorg_auto.php',
        'inkorg_resend.php',
        'inkorg_reminder_open.php',
        'lead_source.php',
        'purchased_template.php',
        'lead_nordsolen.php',
        'wix_kontakt.php',
        'lead_classify.php',
        'kontakt_region_placeholder.php',
        'inkorg_no_email.php',
        'omtago.php',
        'inkorg_follow.php',
        'inkorg_clean.php',
        'inkorg_fast.php',
        'inkorg_klassning.php',
        'inkorg_view_logic.php',
        'inkorg_helpscout_import.php',
        'inkorg_branch_hs.php',
        'kontakter_name_address.php',
        'kontakter_email_key.php',
        'kontakter_set_place.php',
        'contacts_set_phone.php',
        'contacts_field_source.php',
        'graph_person.php',
        'calendar_outlook.php',
        'inkorg_taxonomy.php',
        'webshop.php',
        'webshop_wix.php',
        'wix_spam.php',
        'auth.php',
        'offert_utskick.php',
        'nyhetsbrev.php',
        'send_guard.php',
        'mail_queue.php',
        'kunder:solkampanj.php',
        'restricted_access.php',
        'kunder:restricted_users.php',
    ];
}

/**
 * Varje webbförfrågan: databas, inloggning, session, layout och nödbromsens krok.
 * ordrar, inkorg_auto, contacts_sole, solkampanj och mejlarkivet ligger inte här.
 *
 * @return list<string>
 */
function flow_bootstrap_core_files(): array
{
    return [
        'normalize.php',
        'search/flow_search_norm.php',
        'db.php',
        'people.php',
        'user_responsibility.php',
        'store.php',
        'security.php',
        'auth.php',
        'send_guard.php',
        'mail_queue.php',
        'restricted_access.php',
        'kunder:restricted_users.php',
        'layout.php',
        // Kugghjulet i sidfoten (flow_chrome_foot_html) ritas bara om flow_public_links finns. Utan filen saknar smala sidor kugghjulet.
        'links.php',
        'view_cache.php',
    ];
}

/**
 * Sidor som inte ritar Påminnelser, Kalender, Ordrar, Inkorg eller Kontakter.
 * Värdet är filer utöver kärnan. Okänd sida laddar hela listan.
 *
 * @return array<string, list<string>>
 */
function flow_bootstrap_light_pages(): array
{
    return flow_bootstrap_kund_sidor()['light'] + [
        'links' => ['links.php'],
        'offert' => ['offert.php', 'kunder:sigen.php'],
        'bugg' => ['bugg.php'],
        'crm' => ['flags.php'], // gamla CRM-länkar (kund ≠ 1) omdirigeras i index.php till Kontakter; ingen egen sida
        'logg' => ['inkorg_case.php'],
        'hjalp' => [],
        // Fel och buggar (loggen + databasstorlek + buggrapport i ett). Utan raden laddades alla legacy-filer.
        'fel' => ['log_store.php', 'inkorg_case.php', 'bugg.php'],
        'notes' => ['notes.php', 'notes_store.php'],
        'notiser' => ['sms.php', 'system_mail.php', 'notiser.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_auto.php', 'offert_mall.php', 'fortnox.php', 'offert_utskick.php'],
        'utskick' => ['sms.php', 'system_mail.php', 'notiser.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_auto.php', 'offert_mall.php', 'fortnox.php', 'offert_utskick.php', 'nyhetsbrev.php'],
        // Sökningen läser påminnelsens kund via contacts_sole (flags, kontakter). Bara reminders.php
        // gav fatal error i sök-JSON:en, och rutan stängdes tyst.
        // sack_search.php söker även kontakter (kontakter.php) och ordrar (purchase.php).
        'sack' => ['flags.php', 'filters.php', 'reminders.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'purchase.php', 'sack_search.php'],
        'fullmakter' => ['fullmakt_signed.php', 'datastore.php', 'esign.php'],
        'inkorg-vyer' => ['inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_fast.php'],
        'inkorg-svar' => ['inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_fast.php'],
        'inloggdiag' => [],
        'ai-medarbetare' => [], // rutten (src/ai/AiRoute.php) laddar sina egna filer
        // CLA-69: tidigare faller dessa tyst på "ladda allt".
        // Översikt: dashboard.php och dashboard_stats.php laddar sina egna filer. Räknarna läser påminnelser, kalender och inkorgsärenden.
        'oversikt' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'inkorg_klassning.php'],
        // Att göra: samma filer som Översikten; sidan laddar resten själv.
        'attgora' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'inkorg_klassning.php'],
        // Inställningar: integrationskorten läser Fortnox, Graph, SMS och LLM-status. Ordermallarna (Inköp) laddas av sidan själv, bara för Flow (flow_ext_require_module).
        'installningar' => ['flags.php', 'tenant_secrets.php', 'fortnox_tokens.php', 'fortnox_app_oauth.php', 'spiris_app_oauth.php', 'sms.php', 'inkorg_graph.php', 'graph_person.php', 'inkorg/llm.php', 'inkorg_auto/llm.php', 'inkorg/tilldela_utkast.php', 'Inbox/Repository/MessageRepository.php', 'data_cutover.php', 'jobs.php'],
        // Super Flow Admin (kunder/flowstack): 404 för andra kunder. Kundkoden anropar Graph, SES-inkorg och systemmejl.
        'kunder' => ['inkorg_graph.php', 'inkorg/lagring.php', 'inkorg/vyer_taggar.php', 'graph_person.php', 'ses_inbound.php', 'system_mail.php', 'tenant_secrets.php'],
        // Mätning (kunder/flowstack/MatningPage.php): bara SELECT. Filerna laddas av sidan själv, så listan är tom.
        'matning' => [],
        // Swish Utbetalningar (kunder/flow/swish_payout_ui.php): bara Flow, 404 för andra. Sidan laddar sina egna filer.
        'swish-utbetalning' => [],
        'jordtag' => [],
        // Bara omdirigeringar (index.php): ingen sida ritas.
        'ctastack' => [],
        // PWA-manifestet (index.php: flow_brand_manifest_respond) svarar före inloggningen och hämtas av webbläsaren vid sidladdning. Bara kärnan.
        'manifest' => [],
        'inkorg-kontakter' => [],
        'outlook' => ['bookings.php', 'filters.php'],
        // Kund utan krok för slugen faller på Påminnelser-sidan (okänd sida), så de får Påminnelsers arbetsgrupp. Flow omdirigerar i kundens handler.
        'rot' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'pam_desk.php', 'inkorg_klassning.php'],
        'manuellorder' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'pam_desk.php', 'inkorg_klassning.php'],
        // Samma sida som utskick (flik offerter) efter omdirigering.
        'offertutskick' => ['sms.php', 'system_mail.php', 'notiser.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_auto.php', 'offert_mall.php', 'fortnox.php', 'offert_utskick.php', 'nyhetsbrev.php'],
        // Globalt sök (src/sok/): läser kontakter, ärenden och bokningar. Samma grupp som Påminnelser.
        'sok' => flow_bootstrap_reminders_files(),
        // Orderkopian (src/adminflode) för kund utan egen orderkod. Listan och det första orderkortet i högerkolumnen använder samma filer. Mätt mot full laddning på tre kunder: lista, kort, tavla, tabell, rader, filter. POST laddar allt (post_full_pages).
        'flode' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'contacts_field_source.php', 'reminder_admin.php', 'log_store.php', 'offert.php', 'kunder:sigen.php', 'sms.php', 'ellevio_fullmakt.php', 'seom_fullmakt.php', 'solkoll.php', 'foranmalan_pdf.php', 'omtago.php'],
        // Flows köpsida (p=purchase, bara Flow): kalkylen (offert, Sigen) och orderfilerna. Andra kunder faller på Påminnelser.
        'purchase' => ['flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'purchase.php', 'purchase_store.php', 'ordrar.php', 'offert.php', 'kunder:sigen.php', 'idnr.php'],
        // Inkorgsreglerna (admin): regelmotorn och inkorgens klassning.
        'inkorg-regler' => ['offert_mall.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_rebook.php', 'inkorg_auto.php', 'lead_source.php', 'lead_classify.php', 'inkorg_follow.php', 'inkorg_fast.php', 'graph_person.php'],
        // Bilaga i Inkorgen (index.php anropar flow_inkorg_attachment_send om funktionen finns, annars ritas Påminnelser).
        // inkorg_graph.php behövs för att hämta bilagans innehåll från Microsoft Graph.
        'inkorg-bilaga' => ['inkorg.php', 'inkorg_graph.php'],
        'zapier' => [],
        'csrf' => [],
    ];
}

function flow_bootstrap_use_lazy(): bool
{
    if (!empty($GLOBALS['_FLOW_BOOT_ALL'])) {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_BOOT_LAZY'])) {
        return true;
    }
    if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        return false;
    }
    $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));

    return $script === 'index.php';
}

/**
 * Inloggningssidan och inloggnings-POST behöver inte Ordrar, Inkorg eller
 * resten av den tunga listan. Kakan flow_auth saknas: bara kärnan laddas.
 * Efter lyckad inloggning kommer omdirigeringen och laddar sidan som vanligt.
 */
function flow_bootstrap_skip_heavy_until_login(): bool
{
    if (!empty($GLOBALS['_FLOW_BOOT_ALL'])) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return false;
    }
    if (!flow_bootstrap_use_lazy()) {
        return false;
    }
    $cookie = (string) ($_COOKIE[flow_auth_cookie_name()] ?? '');

    return $cookie === '';
}

function flow_bootstrap_action_is_heavy(string $action): bool
{
    if ($action === '' || !str_contains($action, '.')) {
        return false;
    }
    // KOM-176: läsmarkeringen vid ärendeklick skriver bara trådens läst-karta. Inkorgens egna moduler räcker, inte legacy-listan.
    if ($action === 'inkorg.read') {
        return false;
    }
    $prefix = explode('.', $action, 2)[0];

    // nyhetsbrev sparar bara utkast. Prefixet får inte dra in Graph eller utskick.
    return !in_array($prefix, ['offert', 'bugg', 'notes', 'notiser', 'settings', 'sack', 'logout', 'nyhetsbrev'], true);
}

/**
 * Påminnelsers fillista. Delas av sök, flöde och andra sidor som ritar samma grupp.
 *
 * @return list<string>
 */
function flow_bootstrap_reminders_files(): array
{
    return [
        // Utan datastore.php svarar flow_kontakter_use_sql() falskt på korta intents och kontakterna läses som hela registret.
        'datastore.php',
        'flags.php',
        'filters.php',
        'reminders.php',
        'bookings.php',
        'contacts_sole.php',
        'snapshots.php',
        'kontakter.php',
        'kontakter_name_address.php',
        'pam_desk.php',
        // Mina = samma person som Egna i Inkorg (flow_egna_person). Saknas filen blir Mina okänd.
        'inkorg_klassning.php',
    ];
}

/**
 * Sidor som ritas ofta. De tar kärnan plus den här gruppen, inte hela
 * legacy-listan (ordrar, inkorg_auto, fortnox). POST med tung
 * åtgärd laddar fortfarande hela listan.
 *
 * @return array<string, list<string>>
 */
function flow_bootstrap_work_pages(): array
{
    $reminders = flow_bootstrap_reminders_files();
    $calendar = [
        'flags.php',
        'filters.php',
        'bookings.php',
        'calendar_outlook.php',
        'reminders.php',
        'contacts_sole.php',
        'snapshots.php',
        'kontakter.php',
        'kontakter_name_address.php',
        'graph_person.php',
        'ikk_ui.php',
        'log_store.php',
    ];

    return [
        'reminders' => $reminders,
        'reminder' => $reminders,
        'affarer' => $reminders, // Sälj & drift: Affärer (src/deals.php laddas av index.php)
        'arenden' => $reminders, // Sälj & drift: Ärenden (src/cases.php laddas av index.php)
        'bookings' => $calendar,
        'ordrar' => [
            'flags.php',
            'filters.php',
            'ordrar.php',
            'bookings.php',
            'reminders.php',
            'contacts_sole.php',
            'snapshots.php',
            'kontakter.php',
            'kontakter_name_address.php',
            'purchase.php',
            'solkoll.php',
            'fastighet_refresh.php',
            'sms.php',
        ],
        'kontakter' => [
            'flags.php',
            'filters.php',
            'kontakter.php',
            'kontakter_name_address.php',
            'contacts_sole.php',
            'snapshots.php',
            'reminders.php',
            'bookings.php',
            'purchase.php',
        ],
        // Egna/Alla, mappar, köer (inkorg_klassning) och mejlarkivet (Historik)
        // måste finnas här. Saknas de faller inkorg_fast tyst tillbaka till scope=allas,
        // Inkorg-mappen och bara live-raderna (Historik 9 i stället för ~20 000).
        'inkorg' => [
            'flags.php',
            'inkorg.php', 'inkorg_spam_precheck.php',
            'inkorg_design.php',
            'ikk_ui.php',
            'inkorg_clean.php',
            'inkorg_fast.php',
            'inkorg_store.php',
            'inkorg_klassning.php',
            'inkorg_view_logic.php',
            'lead_source.php',
            'purchased_template.php',
            'lead_nordsolen.php',
            'wix_kontakt.php',
            'lead_classify.php',
            'kontakt_region_placeholder.php',
            'inkorg_helpscout_import.php',
            'inkorg_branch_hs.php',
            'inkorg_graph.php',
            'contacts_sole.php',
            'snapshots.php',
            'kontakter.php',
            'kontakter_name_address.php',
            'graph_person.php',
        ],
    ];
}

/**
 * Öppet orderkort (?p=ordrar&id=) anropar Sigen, offert, fullmakt, systemmejl
 * och webbshop. Hela legacy-listan laddas då. Listan utan id stannar på arbetsgruppen.
 */
function flow_bootstrap_ordrar_card_request(?string $page = null): bool
{
    $page = $page ?? flow_page_slug((string) ($_GET['p'] ?? ''));
    if ($page !== 'ordrar') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }

    return (int) ($_GET['id'] ?? $_GET['open'] ?? 0) > 0;
}

/**
 * "Skapa påminnelse" från Inkorg (p=reminders&ny=1&thread=…) läser ärendet och dess kontakt
 * med funktioner i inkorg.php och inkorg_auto.php. Vanliga Påminnelser laddar dem inte.
 */
function flow_bootstrap_reminder_case_request(?string $page = null): bool
{
    $page = $page ?? flow_page_slug((string) ($_GET['p'] ?? ''));
    if ($page !== 'reminders') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }

    return (string) ($_GET['ny'] ?? '') === '1' && trim((string) ($_GET['thread'] ?? '')) !== '';
}

/** Öppet inkorgsärende anropar funktioner i inkorg_auto. Listan utan id gör det inte. */
function flow_bootstrap_inkorg_thread_request(?string $page = null): bool
{
    $page = $page ?? flow_page_slug((string) ($_GET['p'] ?? ''));
    if ($page !== 'inkorg') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    if (trim((string) ($_GET['id'] ?? '')) !== '') {
        return true;
    }
    $part = strtolower(trim((string) ($_GET['ix_part'] ?? '')));

    return in_array($part, ['thread', 'all'], true);
}

/**
 * Kundernas bidrag till sidlistorna: kunder/<kund>/bootstrap_sidor.php returnerar en statisk array
 * ['light' => slug => filer, 'full_get' => slug => frågeparametrar, 'post_full' => slugs].
 * Ingen tenantupplösning och ingen kod körs utöver return. Fil som inte returnerar array ignoreras.
 *
 * @return array{light: array<string, list<string>>, full_get: array<string, list<string>>, post_full: list<string>}
 */
function flow_bootstrap_kund_sidor(?string $dir = null): array
{
    static $cache = [];
    $dir = $dir ?? dirname(__DIR__) . '/kunder';
    if (isset($cache[$dir])) {
        return $cache[$dir];
    }
    $out = ['light' => [], 'full_get' => [], 'post_full' => []];
    $files = glob($dir . '/*/bootstrap_sidor.php') ?: [];
    sort($files);
    foreach ($files as $file) {
        $part = (static function (string $f) {
            return include $f;
        })($file);
        if (!is_array($part)) {
            continue;
        }
        $out['light'] = array_merge($out['light'], (array) ($part['light'] ?? []));
        $out['full_get'] = array_merge($out['full_get'], (array) ($part['full_get'] ?? []));
        $out['post_full'] = array_values(array_unique(array_merge($out['post_full'], array_values((array) ($part['post_full'] ?? [])))));
    }

    return $cache[$dir] = $out;
}

/**
 * Kundsida som hämtar något (t.ex. uppslag, adresssök) anropar hela kedjan: GET med en ifylld
 * frågeparameter ur full_get laddar allt. Formuläret utan den får den smala listan.
 */
function flow_bootstrap_kund_get_full_request(?string $page = null): bool
{
    $page = $page ?? flow_page_slug((string) ($_GET['p'] ?? ''));
    $params = flow_bootstrap_kund_sidor()['full_get'][$page] ?? [];
    if ($params === []) {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    foreach ($params as $param) {
        if (trim((string) ($_GET[$param] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

/** GET p=notiser&fil= ska bara läsa bilagan, inte Inkorg, Fortnox eller offertmallen. */
function flow_bootstrap_notiser_file_request(): bool
{
    if (flow_page_slug((string) ($_GET['p'] ?? '')) !== 'notiser') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }

    return trim((string) ($_GET['fil'] ?? '')) !== '';
}

/**
 * Interna diagnos- och agentvägar. De körs i auth, gate eller före sidan och anropar
 * många valfria moduler (systemmejl, fellogg, tenant). Sidorna föll på Påminnelsers
 * smala lista sedan CLA-69 steg 2, och därför laddas nu uttryckligen hela legacy-listan igen,
 * precis som före CLA-69.
 * Skäl per slug:
 *  - api: fellogg-API (src/fellogg_api.php)
 *  - maildiag: kunder/flow/mail_diag.php
 *  - whodiag: src/users/UsersPage.php
 *
 * @return list<string>
 */
function flow_bootstrap_full_pages(): array
{
    return ['api', 'maildiag', 'whodiag'];
}

/**
 * Sidor vars POST-vägar körs i index.php innan åtgärdsmodulerna laddas (flow_app_settings_route, kundens page_routes)
 * och som anropar många valfria moduler. POST dit laddar hela listan som förut. GET använder den smala listan.
 * Sidor i kundkrokar har egna POST-vägar som anropar många valfria moduler innan åtgärdsmodulerna laddas.
 *
 * @return list<string>
 */
function flow_bootstrap_post_full_pages(): array
{
    return array_merge(['installningar', 'kunder', 'flode'], flow_bootstrap_kund_sidor()['post_full']);
}

/** Okänd slug får samma smala filer som Påminnelser (index.php ritar Påminnelser för den). */
function flow_bootstrap_effective_page(string $page): string
{
    if (array_key_exists($page, flow_bootstrap_light_pages()) || array_key_exists($page, flow_bootstrap_work_pages()) || in_array($page, flow_bootstrap_full_pages(), true)) {
        return $page;
    }

    return 'reminders';
}

/**
 * Hela listan laddas bara för öppet orderkort, kundspecifika uppslag (Lantmäteriet,
 * adresssök) och POST på post_full-sidor. Övriga sidor använder den smala listan.
 */
function flow_bootstrap_page_wants_full(string $page): bool
{
    if (flow_bootstrap_ordrar_card_request($page)) {
        return true;
    }
    if (in_array($page, flow_bootstrap_full_pages(), true)) {
        return true;
    }
    if (flow_bootstrap_kund_get_full_request($page)) {
        return true;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($page, flow_bootstrap_post_full_pages(), true) && $method !== 'GET' && $method !== 'HEAD') {
        return true;
    }

    return false;
}

/** @param list<string> $files */
function flow_bootstrap_load_files(array $files): void
{
    $started = microtime(true);
    foreach ($files as $file) {
        if ($file === 'test_lead.php') {
            $path = __DIR__ . '/test_lead.php';
            clearstatcache(true, $path);
            require_once $path;
            continue;
        }
        if (str_starts_with($file, 'kunder:')) {
            flow_ext_require(substr($file, 7));
            continue;
        }
        if (!is_file(__DIR__ . '/' . $file)) {
            if (function_exists('flow_ext_is_customer_file') && flow_ext_is_customer_file($file)) {
                flow_ext_require_module($file);
            }
            continue;
        }
        require_once __DIR__ . '/' . $file;
    }
    if (function_exists('flow_timing_span') && $files !== []) {
        $prev = (float) ($GLOBALS['_FLOW_TIMING']['modules'] ?? 0);
        flow_timing_span('modules', ($prev / 1000) + (microtime(true) - $started));
    }
}

/**
 * @return list<string>
 */
function flow_bootstrap_files_for(string $page, string $action = ''): array
{
    if (flow_bootstrap_notiser_file_request()) {
        return array_merge(flow_bootstrap_core_files(), ['notiser.php']);
    }
    if (flow_bootstrap_action_is_heavy($action) || flow_bootstrap_page_wants_full($page)) {
        return flow_bootstrap_legacy_files();
    }
    $page = flow_bootstrap_effective_page($page);
    $files = flow_bootstrap_core_files();
    $extraPages = flow_bootstrap_light_pages()[$page] ?? flow_bootstrap_work_pages()[$page] ?? [];
    foreach ($extraPages as $file) {
        $files[] = $file;
    }
    if (flow_bootstrap_inkorg_thread_request($page)) {
        $files[] = 'inkorg_auto.php';
        $files[] = 'inkorg_case.php';
        $files[] = 'reminders.php';
    }
    if (flow_bootstrap_reminder_case_request($page)) {
        foreach (flow_bootstrap_work_pages()['inkorg'] as $file) {
            $files[] = $file;
        }
        $files[] = 'inkorg_auto.php';
        $files[] = 'inkorg_case.php';
    }
    $prefix = explode('.', $action, 2)[0];
    $extra = [
        // sack.send: systemmejlet går via Inkorg/Graph. Utan dem: "Graph-utskick saknas".
        'sack' => ['system_mail.php', 'kontakter_dedupe.php', 'sms.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_graph.php', 'inkorg_outbound.php', 'lead_source.php', 'graph_person.php'],
        'notiser' => ['offert_mall.php', 'fortnox.php', 'offert_utskick.php'],
        'nyhetsbrev' => ['nyhetsbrev.php'],
        'purchase' => ['offert.php', 'kunder:sigen.php', 'idnr.php'],
        'inkop' => ['inkop.php'],
    ];
    foreach ($extra[$prefix] ?? [] as $file) {
        $files[] = $file;
    }

    return array_values(array_unique($files));
}

function flow_bootstrap_load_page_modules(): void
{
    if (!flow_bootstrap_use_lazy() || !empty($GLOBALS['_FLOW_BOOT_PAGE_LOADED'])) {
        return;
    }
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
    if (flow_bootstrap_notiser_file_request()) {
        flow_bootstrap_load_files(['notiser.php']);

        return;
    }
    $page = flow_page_slug((string) ($_GET['p'] ?? 'reminders'));
    // Först originalslugen: post_full-sidor (flode, kundsidor) finns inte i listorna och skulle annars bli reminders.
    if (flow_bootstrap_page_wants_full($page)) {
        flow_bootstrap_load_files(flow_bootstrap_legacy_files());

        return;
    }
    $page = flow_bootstrap_effective_page($page);
    $files = flow_bootstrap_light_pages()[$page] ?? flow_bootstrap_work_pages()[$page] ?? [];
    if (flow_bootstrap_inkorg_thread_request($page)) {
        $files[] = 'inkorg_auto.php';
        $files[] = 'inkorg_case.php';
        $files[] = 'reminders.php';
    }
    if (flow_bootstrap_reminder_case_request($page)) {
        foreach (flow_bootstrap_work_pages()['inkorg'] as $file) {
            $files[] = $file;
        }
        $files[] = 'inkorg_auto.php';
        $files[] = 'inkorg_case.php';
    }
    flow_bootstrap_load_files($files);
}

function flow_bootstrap_load_action_modules(string $action): void
{
    if (!flow_bootstrap_use_lazy() || $action === '') {
        return;
    }
    if (flow_bootstrap_action_is_heavy($action)) {
        flow_bootstrap_load_files(flow_bootstrap_legacy_files());

        return;
    }
    $offerSend = ['offert.enable', 'offert.test_preview', 'offert.test_send', 'offert.test_send_one', 'offert.backfill_preview', 'offert.backfill_send', 'offert.mall_spara', 'offert.mall_aterstall', 'offert.mall_version', 'offert.mall_fil', 'offert.mall_dolj', 'offert.mall_aterfil', 'offert.mall_forhands'];
    if (in_array($action, $offerSend, true)) {
        flow_bootstrap_load_files(flow_bootstrap_legacy_files());

        return;
    }
    $prefix = explode('.', $action, 2)[0];
    $extra = [
        // sack.send: systemmejlet går via Inkorg/Graph. Utan dem: "Graph-utskick saknas".
        'sack' => ['system_mail.php', 'kontakter_dedupe.php', 'sms.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_graph.php', 'inkorg_outbound.php', 'lead_source.php', 'graph_person.php'],
        'notiser' => ['sms.php', 'system_mail.php', 'notiser.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_auto.php', 'offert_mall.php', 'fortnox.php', 'offert_utskick.php'],
        'nyhetsbrev' => ['nyhetsbrev.php'],
        'notes' => ['notes.php', 'notes_store.php'],
        'bugg' => ['bugg.php'],
        'offert' => ['offert.php', 'kunder:sigen.php'],
        'purchase' => ['purchase.php', 'purchase_store.php', 'offert.php', 'kunder:sigen.php', 'idnr.php'],
        'inkop' => ['inkop.php'],
    ];
    flow_bootstrap_load_files($extra[$prefix] ?? []);
}

$flowBootPage = flow_page_slug((string) ($_GET['p'] ?? 'reminders'));
$flowGraphHook = (string) ($_GET['graph_hook'] ?? '') === '1';
if (!empty($GLOBALS['_FLOW_UTSKICK_PUBLIC'])) {
    flow_bootstrap_load_files([
        'normalize.php',
        'db.php',
        'people.php',
        'store.php',
        'security.php',
        'auth.php',
        'utskick_gate.php',
        'utskick_token.php',
        'utskick_suppress.php',
        'utskick_events.php',
        'utskick_render.php',
        'utskick_public.php',
    ]);
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
} elseif (!empty($GLOBALS['_FLOW_WARM'])) {
    flow_bootstrap_load_files(flow_bootstrap_core_files());
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
} elseif ($flowGraphHook) {
    // Kroken har ingen inloggningskaka. Utan de här filerna blir tom kropp 500.
    flow_bootstrap_load_files(array_merge(flow_bootstrap_core_files(), ['store.php', 'datastore.php', 'remain_sql.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_graph.php']));
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
} elseif (flow_bootstrap_skip_heavy_until_login()) {
    flow_bootstrap_load_files(flow_bootstrap_core_files());
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
} elseif (!flow_bootstrap_use_lazy() || flow_bootstrap_page_wants_full($flowBootPage)) {
    flow_bootstrap_load_files(flow_bootstrap_legacy_files());
    $GLOBALS['_FLOW_BOOT_PAGE_LOADED'] = true;
} else {
    flow_bootstrap_load_files(flow_bootstrap_core_files());
}
unset($flowBootPage, $flowGraphHook);

/** Falsk när config har background_jobs = false. Standard är på. */
function flow_background_enabled(): bool
{
    return (bool) (flow_config()['background_jobs'] ?? true);
}

/** Cron-ingångar avvisar här när bakgrundsarbete är av. Returnerar aldrig då. */
function flow_background_reject_cron(): void
{
    if (flow_background_enabled()) {
        return;
    }
    $out = json_encode(['ok' => false, 'error' => 'Bakgrundsarbete är av.']);
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        fwrite(STDOUT, $out . PHP_EOL);
        exit(0);
    }
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo $out;
    exit;
}

/**
 * SQLite finns bara för testharnessen och CI (tests/flow_test_sqlite.php, FLOW_TEST, FLOW_ISOLATION).
 * Aldrig produktion: produktion kör bara MySQL/MariaDB.
 */
function flow_sqlite_harness(): bool
{
    if (!empty($GLOBALS['FLOW_TEST']) || getenv('FLOW_TEST') === '1' || getenv('FLOW_ISOLATION') === '1'
        || getenv('FLOW_TEST_TEMP_SQLITE') === '1' || function_exists('flow_store_pdo_override')) {
        return true;
    }
    // Testernas underprocesser pekar ut en datakatalog under systemets temp. Produktionens ligger aldrig där.
    $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
    foreach ([$GLOBALS['_FLOW_DATA_DIR'] ?? null, getenv('FLOW_DATA_DIR')] as $dir) {
        $dir = is_string($dir) ? str_replace('\\', '/', trim($dir)) : '';
        // Produktionens datakatalog heter aldrig flow-ci-shm-*; bara testkörarens tmpfs under /dev/shm.
        if ($dir !== '' && (($tmp !== '' && str_starts_with($dir, $tmp . '/')) || str_contains($dir, '/flow-ci-shm-'))) {
            return true;
        }
    }
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['argv'][0] ?? ''));
    $real = $script === '' ? false : realpath($script);
    $script = str_replace('\\', '/', $real === false ? $script : $real);

    return PHP_SAPI === 'cli' && preg_match('#(^|/)tests/[^/]+\.php$#', $script) === 1;
}

function flow_config(bool $reload = false): array
{
    static $config;
    if ($reload) {
        $config = null;
    }
    if ($config !== null) {
        return $config;
    }

    $defaults = [
        'timezone' => FLOW_TZ,
        // Bakgrundsarbete (cron-ingångar, mejlkö och offertutskick efter sidvisning). Av vid parallell drift mot samma DB.
        'background_jobs' => true,
        // false: ingen CREATE, ALTER, DROP eller indexändring. Av vid parallell drift mot flows databas.
        'schema_ddl' => true,
        // Strömbrytare för flera tenants (src/tenant.php). Av: allt är tenant 1 och inga tenant-tabeller skapas.
        'tenant_mode' => false,
        // Uppladdade e-signeringsoriginal. Dagar efter signering, återkallelse eller utgång.
        'esign_original_retention_days' => 365,
        // Inloggningens glidande giltighet i dagar (1..400, annars 30). Se flow_auth_ttl().
        'auth_session_days' => 30,
        'outgoing_webhook_url' => '',
        'incoming_webhook_token' => '',
        'db' => [
            // Produktion: bara mysql. sqlite är default bara i testharnessen (endast testharnessen/CI, aldrig produktion).
            'driver' => flow_sqlite_harness() ? 'sqlite' : 'mysql',
            'sqlite_path' => flow_sqlite_harness() ? flow_data_dir() . '/app.sqlite' : '',
            'json_path' => flow_data_dir() . '/store.json',
            'mysql' => [
                'host' => 'localhost',
                'name' => '',
                'user' => '',
                'pass' => '',
                'charset' => 'utf8mb4',
            ],
        ],
        // Inkorg: läs status, assignee, deleted, list_open, hs_import och json_email från genererade kolumner när de finns. false stänger av.
        'inkorg_json_cols' => true,
        // Historik-sök via search_text. Av tills flaggan slås på, även när kökolumnerna är på.
        'inkorg_search_cols' => false,
    ];

    $loaded = flow_config_first(true, $reload);

    $config = flow_privatize_config(array_replace_recursive($defaults, $loaded));
    return $config;
}

function flow_boot_session(): void
{
    $config = flow_config();
    $tz = $config['timezone'] ?: FLOW_TZ;
    date_default_timezone_set($tz);
    flow_start_session();
}

function flow_boot_store(): FlowStore
{
    unset($GLOBALS['_FLOW_AUTH_EPOCH_DEFER']);
    $store = flow_store();
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once __DIR__ . '/tenant.php';
        flow_tenant_boot();
        if (!flow_ext_tenant_known() && (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg')) {
            $GLOBALS['_FLOW_EXT_TENANT_ASSUME'] = true; // cron/tools väljer ingen tenant: standardkunden som förut
        }
        flow_ext_flush_modules(); // kundens kodfiler som bokfördes före tenantvalet (cron, webhooks, tools)
    }
    flow_ensure_incoming_token($store);

    return $store;
}

function flow_boot(): FlowStore
{
    flow_boot_session();

    return flow_boot_store();
}

/** Delanrop från inkorgen (lista, tråd, räknare). Tom sträng för en vanlig sidvisning. */
function flow_inkorg_ix_part(): string
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return '';
    }
    if ((string) ($_GET['p'] ?? '') !== 'inkorg') {
        return '';
    }
    $part = (string) ($_GET['ix_part'] ?? '');

    return in_array($part, ['list', 'thread', 'counts', 'app', 'all', 'attachments'], true) ? $part : '';
}

/**
 * Ett inkorgs-delanrop åt gången. Sessionen släpps innan databasen öppnas,
 * så nästa klick inte köar bakom låset med en egen anslutning.
 */
function flow_inkorg_part_enter(): FlowStore
{
    flow_boot_session();
    flow_gate();
    // Bolaget i adressen ska vara sparat innan sessionen släpps. Annars
    // ritar nästa anrop utan box den förra mejlboxen.
    if (function_exists('flow_inkorg_box')) {
        flow_inkorg_box();
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $partNow = flow_inkorg_ix_part();
    if ($partNow === 'thread') {
        // Tråden ritas även när platsen är upptagen. busy/stale utan html lämnar «Öppnar ärendet…».
        $slot = function_exists('flow_db_slot_acquire') ? flow_db_slot_acquire(2) : 'open';
        if ($slot === null) {
            $slot = 'open';
        }
    } else {
        $slot = function_exists('flow_db_slot_acquire') ? flow_db_slot_acquire(1) : 'open';
        if ($slot === null) {
            if (function_exists('flow_inkorg_trace_event')) {
                flow_inkorg_trace_event('part_enter.slot_busy', null, ['part' => $partNow, 'scope' => strtolower(trim((string) ($_GET['scope'] ?? '')))]);
            }
            flow_json(['ok' => true, 'busy' => 1, 'retry' => 1, 'stale' => 1]);
        }
    }
    $GLOBALS['_FLOW_IX_SLOT'] = $slot;
    register_shutdown_function(static function () use ($slot): void {
        if (function_exists('flow_finish_http_response')) {
            flow_finish_http_response();
        }
        if (function_exists('flow_db_slot_release')) {
            flow_db_slot_release($slot);
        }
    });

    $store = flow_boot_store();
    // Uppskjuten förnyelse av flow_auth (flow_gate körde före butiken). Nekas den är epoch/generation ändrad.
    if (function_exists('flow_auth_recheck_or_login') && !flow_auth_recheck_or_login(true)) {
        flow_json(['ok' => false, 'error' => 'unauthorized', 'login' => 1], 401);
    }

    return $store;
}

function flow_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443';
}

function flow_request_is_prefetch(): bool
{
    $purpose = strtolower((string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''));
    if ($purpose !== '' && (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender') || str_contains($purpose, 'preview'))) {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'prefetch';
}

/**
 * Förhämtning, synk, inkorgens värmning och korta intents läser sessionen
 * och släpper den direkt. De skriver inte, så nästa klick inte köar på flock.
 */
function flow_request_session_readonly(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    if (flow_request_is_prefetch()) {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if (in_array($intent, ['sync', 'card', 'side', 'threads', 'rows', 'calendar-log', 'more', 'page', 'search', 'list', 'get', 'reminder-names', 'calendar-bookings', 'calendar-outlook', 'calendar-match-debug', 'calendar-search', 'calendar-list'], true)) {
        return true;
    }
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() !== '') {
        return true;
    }

    return false;
}

/**
 * Kaknamn och kaksökväg ur config (cookie_session_name, cookie_auth_name, cookie_path).
 * Utan inställning: flow, flow_auth och /. Ogiltigt värde ger standarden.
 */
function flow_cookie_setting(string $key, string $default, string $pattern): string
{
    $value = trim((string) (flow_config()[$key] ?? ''));

    return $value !== '' && preg_match($pattern, $value) === 1 ? $value : $default;
}

function flow_session_cookie_name(): string
{
    return flow_cookie_setting('cookie_session_name', 'flow', '/\A[A-Za-z0-9_]{1,64}\z/');
}

function flow_auth_cookie_name(): string
{
    return flow_cookie_setting('cookie_auth_name', 'flow_auth', '/\A[A-Za-z0-9_]{1,64}\z/');
}

function flow_cookie_path(): string
{
    return flow_cookie_setting('cookie_path', '/', '#\A/[A-Za-z0-9/_.~-]*\z#');
}

/** Sessionens livslängd följer inloggningen (flow_auth_ttl, 30 dagar), samma för alla kunder. */
function flow_session_ttl(): int
{
    return function_exists('flow_auth_ttl') ? flow_auth_ttl() : 30 * 24 * 60 * 60;
}

/** Skickar sessionskakan igen med full livslängd när inloggningen förnyas (glidande, i takt med flow_auth). */
function flow_session_cookie_refresh(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || headers_sent()) {
        return;
    }
    $id = session_id();
    if ($id === '' || preg_match('/\A[A-Za-z0-9,-]{16,128}\z/', $id) !== 1) {
        return;
    }
    // PHP skickar bara Set-Cookie för en ny session; en befintlig behöver omskicket för att glida. Ingen dubblett om session_start just skickade en.
    foreach (headers_list() as $h) {
        if (stripos($h, 'Set-Cookie: ' . session_name() . '=') === 0) {
            return;
        }
    }
    setcookie(session_name(), $id, [
        'expires' => time() + flow_session_ttl(),
        'path' => flow_cookie_path(),
        'secure' => flow_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function flow_start_session(): void
{
    $skipSession = PHP_SAPI === 'cli' || !empty($GLOBALS['FLOW_NO_SESSION']);
    if (session_status() === PHP_SESSION_ACTIVE || $skipSession) {
        return;
    }
    if (flow_request_is_prefetch() && empty($_COOKIE[flow_session_cookie_name()]) && empty($_COOKIE[session_name()])) {
        $GLOBALS['FLOW_NO_SESSION'] = true;
        return;
    }
    session_name(flow_session_cookie_name());
    session_set_cookie_params([
        'lifetime' => flow_session_ttl(),
        'path' => flow_cookie_path(),
        'secure' => flow_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $readonly = flow_request_session_readonly();
    $waitFrom = microtime(true);
    if ($readonly) {
        session_start(['read_and_close' => true]);
        $GLOBALS['_FLOW_SESSION_READONLY'] = true;
        $GLOBALS['_FLOW_SESSION_RELEASED'] = true;
    } else {
        session_start();
    }
    $wait = microtime(true) - $waitFrom;
    // Sessionsfilens flock sitter inuti session_start. Båda spannen är den väntan.
    if (function_exists('flow_timing_span')) {
        flow_timing_span('sess_wait', $wait);
        flow_timing_span('lock_wait', $wait);
    }
    if ($wait >= 0.5) {
        $slowMs = (int) round($wait * 1000);
        register_shutdown_function(static function () use ($slowMs): void {
            if (function_exists('flow_finish_http_response')) {
                flow_finish_http_response();
            }
            if (function_exists('flow_log_slow_request')) {
                $page = function_exists('flow_timing_page_slug')
                    ? flow_timing_page_slug((string) ($_GET['p'] ?? ''))
                    : 'okand';
                flow_log_slow_request('session', $page, $slowMs, 'sess_wait');
            }
        });
    }
    // Tom session vid start = ny eller bortstädad session. Bara diagnostik för felloggen.
    $GLOBALS['_FLOW_SESSION_FRESH'] = $_SESSION === [];
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi !== 'cli' && $sapi !== 'phpdbg') {
        // Epoch läses när butiken öppnas, efter att låset släppts.
        $GLOBALS['_FLOW_AUTH_EPOCH_DEFER'] = true;
    }
}

function flow_normalize_base_path(string $raw): string
{
    $raw = trim(str_replace('\\', '/', $raw));
    if ($raw === '' || $raw === '/' || $raw === '.') {
        return '';
    }
    return '/' . trim($raw, '/');
}

function flow_configured_base_path(): ?string
{
    $env = getenv('FLOW_BASE_PATH');
    if ($env !== false) {
        return flow_normalize_base_path($env);
    }
    $config = flow_config();
    if (!array_key_exists('base_path', $config) || $config['base_path'] === null) {
        return null;
    }
    return flow_normalize_base_path((string) $config['base_path']);
}

function flow_base_path(): string
{
    $configured = flow_configured_base_path();
    if ($configured !== null) {
        return $configured;
    }

    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    if ($script === '' || $script === '/') {
        $script = '/index.php';
    }
    // rot/ is a page folder, not the app root. Assets and nav live one folder up.
    if (preg_match('#/rot(?:/[^/]+\.php|/)?$#', $script)) {
        $script = (string) preg_replace('#/rot(?:/[^/]+\.php|/)?$#', '/index.php', $script);
    }
    $dir = dirname($script);
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        return '';
    }
    return rtrim($dir, '/');
}

/**
 * Mål för en gammal /bokning-adress. $map (kundens, t.ex. kunder/flow/) får skriva om [sökväg, fråga] först.
 *
 * @param (callable(string, string): array{0: string, 1: string})|null $map
 */
function flow_legacy_bokning_target(?string $uri = null, ?callable $map = null): string
{
    $uri = $uri ?? (string) ($_SERVER['REQUEST_URI'] ?? '/bokning');
    $parts = parse_url($uri);
    $path = str_replace('\\', '/', (string) ($parts['path'] ?? '/bokning'));
    $query = (string) ($parts['query'] ?? '');

    if (preg_match('#^/bokning(?=/|$)#', $path)) {
        $path = (string) preg_replace('#^/bokning#', '', $path);
    }
    $path = '/' . ltrim($path, '/');
    if ($map !== null) {
        [$path, $query] = $map($path, $query);
    }

    $base = flow_configured_base_path();
    if ($base === null || $base === '/bokning') {
        $base = '';
    }

    $target = $base . $path;
    if ($target === '' || str_starts_with($target, '//') || str_contains($target, '\\')) {
        $target = '/';
    }
    if ($query !== '') {
        $target .= '?' . $query;
    }
    return $target;
}

function flow_page_slug(string $raw): string
{
    $page = strtolower(trim($raw));
    $page = preg_replace('/[^a-z-]/', '', $page) ?? '';
    $page = trim($page, '-');
    if ($page === 'kalkyl') {
        return 'offert';
    }
    return $page !== '' ? $page : 'reminders';
}

/** Öppna sessionen igen om den stängdes innan ett $_SESSION-skriv. */
/**
 * Efter read_and_close: öppna skrivbart, kör $write, stäng igen.
 * $_SESSION behåller värdet så samma svar och nästa anrop ser det.
 */
function flow_session_write_once(callable $write): bool
{
    if (!empty($GLOBALS['FLOW_NO_SESSION'])) {
        return false;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $write();

        return true;
    }
    if (session_status() !== PHP_SESSION_NONE) {
        return false;
    }
    $readonly = !empty($GLOBALS['_FLOW_SESSION_READONLY']);
    $GLOBALS['_FLOW_SESSION_READONLY'] = false;
    $ok = @session_start();
    if ($ok !== true || session_status() !== PHP_SESSION_ACTIVE) {
        if ($readonly) {
            $GLOBALS['_FLOW_SESSION_READONLY'] = true;
        }

        return false;
    }
    try {
        $write();
    } finally {
        session_write_close();
        $GLOBALS['_FLOW_SESSION_READONLY'] = true;
        $GLOBALS['_FLOW_SESSION_RELEASED'] = true;
    }

    return true;
}

function flow_session_resume(): void
{
    if (!empty($GLOBALS['_FLOW_SESSION_READONLY']) || !empty($GLOBALS['FLOW_NO_SESSION']) || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        @session_start();
        return;
    }
    flow_start_session();
}

/**
 * Absolut adress för länkar som lämnar appen (personalnotiser, webhook, OAuth).
 * Tillåten Host byter basen när config är en tillåten bas utan extra sökväg.
 * Okänd Host faller tillbaka på config, annars platshållaren. base_path läggs till.
 */
function flow_public_url(string $path = ''): string
{
    if (!function_exists('flow_public_base_resolved')) {
        require_once __DIR__ . '/public_host.php';
    }
    $cfg = flow_config();
    $configured = trim((string) ($cfg['public_base'] ?? $cfg['public_base_url'] ?? ''));
    $base = flow_public_base_resolved($configured);
    if ($base === '' || preg_match('#^https?://[^\s<>"\']+$#i', $base) !== 1) {
        return 'https://flowstack.example.test/' . ltrim($path, '/');
    }
    $base = rtrim($base, '/');
    $sub = (string) flow_configured_base_path();
    // public_base som redan slutar på base_path får det inte dubbelt.
    if ($sub !== '' && str_ends_with($base, $sub)) {
        $sub = '';
    }

    return $base . $sub . '/' . ltrim($path, '/');
}

/** Fullmaktens bas-URL även när fullmakt/lib/bootstrap.php inte är laddad (samma ordning som fullmakt_public_base). */
function flow_fullmakt_base(): string
{
    if (function_exists('fullmakt_public_base')) {
        return rtrim(fullmakt_public_base(), '/');
    }
    $env = getenv('FULLMAKT_PUBLIC_URL');
    if (is_string($env) && trim($env) !== '') {
        return rtrim(trim($env), '/');
    }
    if (!function_exists('flow_tenant_web_base')) {
        require_once __DIR__ . '/public_host.php';
    }
    // Samma ordning som fullmakt_public_base: kundvärden före config fullmakt_public_url men efter env, avsiktligt; hoppas över med FLOW_PUBLIC_BASE.
    $w = empty($GLOBALS['FLOW_PUBLIC_BASE']) && function_exists('flow_tenant_param') ? flow_tenant_web_base(flow_tenant_param()) : null;
    if ($w !== null) {
        return $w . '/fullmakt'; // samma gren som fullmakt_public_base
    }
    $cfg = trim((string) (flow_config()['fullmakt_public_url'] ?? ''));
    if ($cfg !== '' && preg_match('#^https://[^\s<>"\']+$#i', $cfg) === 1) {
        if (!function_exists('flow_rebase_allowlisted_url')) {
            require_once __DIR__ . '/public_host.php';
        }
        $public = trim((string) (flow_config()['public_base'] ?? flow_config()['public_base_url'] ?? ''));

        return flow_rebase_allowlisted_url(rtrim($cfg, '/'), $public);
    }

    return flow_public_url('fullmakt');
}

/**
 * Länk som mejlas till personal/kund och ska landa på kundens egen webbvärd när serves_web=1. Annars exakt flow_public_url.
 * flow_public_url ändras inte (Graph-webhook och OAuth-redirect måste stanna på flow).
 */
function flow_tenant_public_url(string $path = ''): string
{
    if (!function_exists('flow_tenant_web_base')) {
        require_once __DIR__ . '/public_host.php';
    }
    $w = empty($GLOBALS['FLOW_PUBLIC_BASE']) ? flow_tenant_web_base(flow_tenant_param()) : null;

    return $w !== null ? $w . '/' . ltrim($path, '/') : flow_public_url($path);
}

function flow_url(string $path = ''): string
{
    $base = flow_base_path();
    $path = ltrim($path, '/');
    if ($path === '') {
        return $base === '' ? '/' : $base . '/';
    }
    return ($base === '' ? '' : $base) . '/' . $path;
}

/**
 * Egen CSS/JS under assets/ med ?v=innehållets hash.
 * Varje fil har sin egen version, så en delvis deploy bara bustar det som ändrats.
 * En hårdkodad ?v=3 (eller &v=3) i sökvägen byts ut.
 * Nginx ignorerar .htaccess. Hashen är cache-nyckeln tillsammans med
 * Cache-Control immutable i webbserverns konfiguration.
 */
function flow_asset_url(string $path): string
{
    $path = ltrim(str_replace('\\', '/', $path), '/');
    $extra = '';
    $qpos = strpos($path, '?');
    if ($qpos !== false) {
        $extra = substr($path, $qpos + 1);
        $path = substr($path, 0, $qpos);
    }
    $file = FLOW_ROOT . '/' . $path;
    $v = flow_asset_version_token($file);
    $keep = [];
    if ($extra !== '') {
        foreach (explode('&', $extra) as $pair) {
            if ($pair === '' || str_starts_with($pair, 'v=')) {
                continue;
            }
            $keep[] = $pair;
        }
    }
    $keep[] = 'v=' . $v;

    return flow_url($path) . '?' . implode('&', $keep);
}

/** @see flow_asset_url() */
function flow_asset(string $rel): string
{
    return flow_asset_url($rel);
}

/**
 * Delfiler till de tre stora arken (filuppdelning, KOM-124). Basarket (:root och tokens först) laddas
 * som förut; delfilerna laddas DIREKT efter basarket, i den här ordningen, så kaskaden är densamma som
 * när arket var en fil. Inget @import. Samma lista finns i assets/js/shell.js (pageStyleHrefs) och som
 * markeringsrad `uppdelning:` sist i basarket (tests/css_delar_test.php håller dem lika).
 *
 * @return list<string> sökvägar relativt roten, tom för ark utan delar
 */
function flow_css_parts(string $rel): array
{
    static $parts = [
        'assets/css/app.css' => ['assets/css/app-del2.css', 'assets/css/app-del3.css', 'assets/css/app-del4.css'],
        'assets/css/paminnelser.css' => ['assets/css/paminnelser-del2.css', 'assets/css/paminnelser-del3.css', 'assets/css/paminnelser-del4.css'],
        'assets/css/inkorg.css' => ['assets/css/inkorg-del2.css', 'assets/css/inkorg-del3.css', 'assets/css/inkorg-del4.css'],
    ];

    return $parts[ltrim(str_replace('\\', '/', $rel), '/')] ?? [];
}

/**
 * Delfiler till assets/js/app.js (filuppdelning, KOM-124): sju fristående toppnivå-IIFE:er som förut låg efter
 * kärnan i samma fil. Kärnan (app.js) laddas som förut; delarna laddas DIREKT efter app.js som egna script, i den här
 * ordningen, överallt där app.js laddas (layout.php, assets/js/shell.js, view_cache.php). Delarna delar inga lokala
 * namn med kärnan. Samma lista står som markeringsrad `uppdelning:` sist i app.js (tests/js_delar_test.php håller dem lika).
 *
 * @return list<string> sökvägar relativt roten, tom för script utan delar
 */
function flow_js_parts(string $rel): array
{
    static $parts = [
        'assets/js/app.js' => [
            'assets/js/app-datumvaljare.js',
            'assets/js/app-sigen-kalkyl.js',
            'assets/js/app-offert-ev.js',
            'assets/js/app-offert-spara.js',
            'assets/js/app-kalender-konton.js',
            'assets/js/app-rot.js',
            'assets/js/app-mall.js',
        ],
    ];

    return $parts[ltrim(str_replace('\\', '/', $rel), '/')] ?? [];
}

/** Tolv tecken av filens sha256. Samma innehåll ger samma ?v= även om mtime flyttas. */
function flow_asset_version_token(string $file): string
{
    if (!is_file($file)) {
        return '0';
    }
    static $mem = [];
    $mtime = (int) filemtime($file);
    $size = (int) filesize($file);
    $key = $file . '|' . $mtime . '|' . $size;
    if (isset($mem[$key])) {
        return $mem[$key];
    }
    $apcu = 'flow_av_' . hash('sha256', $key);
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch($apcu, $ok);
        if ($ok && is_string($hit) && preg_match('/\A[0-9a-f]{12}\z/', $hit) === 1) {
            $mem[$key] = $hit;

            return $hit;
        }
    }
    $disk = sys_get_temp_dir() . '/flow-av-' . substr(hash('sha256', $key), 0, 24);
    if (is_file($disk)) {
        $hit = trim((string) file_get_contents($disk));
        if (preg_match('/\A[0-9a-f]{12}\z/', $hit) === 1) {
            $mem[$key] = $hit;
            if (function_exists('apcu_store')) {
                apcu_store($apcu, $hit, 86400);
            }

            return $hit;
        }
    }
    $hash = hash_file('sha256', $file);
    $token = is_string($hash) ? substr($hash, 0, 12) : '0';
    $mem[$key] = $token;
    if (function_exists('apcu_store')) {
        apcu_store($apcu, $token, 86400);
    }
    if ($token !== '0') {
        @file_put_contents($disk, $token, LOCK_EX);
    }

    return $token;
}

/** @return array<string, string> */
function flow_asset_versions(): array
{
    $flowAssetsStarted = microtime(true);
    try {
        $out = [];
        foreach (['assets/js', 'assets/css'] as $dir) {
            foreach (array_merge(glob(FLOW_ROOT . '/' . $dir . '/*.js') ?: [], glob(FLOW_ROOT . '/' . $dir . '/*.css') ?: []) as $file) {
                $rel = $dir . '/' . basename($file);
                $out[$rel] = flow_asset_version_token($file);
            }
        }

        return $out;
    } finally {
        if (function_exists('flow_calendar_perf_add')) {
            flow_calendar_perf_add('assets', microtime(true) - $flowAssetsStarted);
        }
    }
}

/** Klockan. Test fryser den med $GLOBALS['_FLOW_CLOCK'] ('Y-m-d H:i:s' lokal tid); i drift alltid riktig tid. */
function flow_clock_now(): DateTimeImmutable
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $fixed = $GLOBALS['_FLOW_CLOCK'] ?? null;
    return is_string($fixed) && $fixed !== '' ? new DateTimeImmutable($fixed, $tz) : new DateTimeImmutable('now', $tz);
}

function flow_now(): string
{
    return flow_clock_now()->format('Y-m-d H:i:s');
}

function flow_iso(string $local): string
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $local, $tz);
    if (!$dt) {
        $dt = new DateTimeImmutable($local, $tz);
    }
    return $dt->format('c');
}

function flow_parse_datetime(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $value = str_replace('T', ' ', $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
        $value .= ':00';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $tz);
    if (!$dt) {
        try {
            $dt = new DateTimeImmutable($value, $tz);
        } catch (Exception) {
            return null;
        }
    }
    return $dt->format('Y-m-d H:i:s');
}

function flow_parse_reminder_due(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        $tz = new DateTimeZone(date_default_timezone_get());
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
        if (!$dt) {
            return null;
        }
        return $dt->format('Y-m-d') . ' 00:00:00';
    }
    return flow_parse_datetime($value);
}

function flow_setting(FlowStore $store, string $key, ?string $default = null): ?string
{
    return $store->setting($key, $default);
}

function flow_set_setting(FlowStore $store, string $key, string $value): void
{
    $store->setSetting($key, $value);
}

function flow_incoming_token_privat_file(): string
{
    if (!empty($GLOBALS['_FLOW_INCOMING_TOKEN_FILE']) && is_string($GLOBALS['_FLOW_INCOMING_TOKEN_FILE'])) {
        return $GLOBALS['_FLOW_INCOMING_TOKEN_FILE'];
    }
    $root = realpath(FLOW_ROOT);
    if ($root === false) {
        $root = FLOW_ROOT;
    }
    return flow_privat_dir_or($root) . '/incoming-token.txt';
}

function flow_read_token_file(string $file): string
{
    if (!is_file($file) || !is_readable($file)) {
        return '';
    }
    $raw = file_get_contents($file);
    if (!is_string($raw)) {
        return '';
    }
    return trim($raw);
}

/** Token som en explicit rotation skrev. Null om ingen rotation är gjord. */
function flow_incoming_token_if_rotated(FlowStore $store): ?string
{
    if (trim((string) flow_setting($store, flow_tenant_settings_key('incoming_webhook_rotated'), '')) !== '1') {
        return null;
    }
    $token = trim((string) flow_setting($store, flow_tenant_settings_key('incoming_webhook_token'), ''));
    return $token !== '' ? $token : null;
}

/**
 * Token som hook.php tar emot, utan att skapa eller byta den.
 * En rotation (flaggan) går före config och filer.
 */
function flow_incoming_token_current(FlowStore $store): string
{
    $rotated = flow_incoming_token_if_rotated($store);
    if ($rotated !== null) {
        return $rotated;
    }
    // Config, privat/ och data/ bär kund 1:s token. Andra kunder har bara sin egen settings-rad.
    if (flow_tenant_param() !== 1) {
        $own = flow_setting($store, flow_tenant_settings_key('incoming_webhook_token'));

        return is_string($own) ? trim($own) : '';
    }
    $fromConfig = trim((string) (flow_config()['incoming_webhook_token'] ?? ''));
    if ($fromConfig !== '') {
        return $fromConfig;
    }
    $fromPrivat = flow_read_token_file(flow_incoming_token_privat_file());
    if ($fromPrivat !== '') {
        return $fromPrivat;
    }
    foreach ([flow_data_dir() . '/incoming-token.txt', flow_public_data_dir() . '/incoming-token.txt'] as $file) {
        $legacy = flow_read_token_file($file);
        if ($legacy !== '') {
            return $legacy;
        }
    }
    $existing = flow_setting($store, 'incoming_webhook_token');
    return is_string($existing) ? trim($existing) : '';
}

/** Visningsform. Hela hemligheten ingår inte. */
function flow_mask_incoming_token(string $token): string
{
    $token = trim($token);
    if ($token === '') {
        return '';
    }
    $hidden = str_repeat('•', 8);
    if (str_starts_with($token, $hidden)) {
        $rest = substr($token, strlen($hidden));
        if ($rest === '' || (strlen($rest) === 4 && preg_match('/^[\x20-\x7E]{4}$/', $rest) === 1)) {
            return $token;
        }
    }
    $len = strlen($token);
    $masked = $len <= 8 ? $hidden : ($hidden . substr($token, -4));
    if ($masked === $token || str_contains($masked, $token)) {
        return str_repeat('•', 12);
    }
    return $masked;
}

function flow_write_incoming_token_privat(string $token): void
{
    $privatFile = flow_incoming_token_privat_file();
    $parent = dirname($privatFile);
    if ($token === '' || !is_dir($parent) || !is_writable($parent)) {
        return;
    }
    $tmp = $parent . '/.incoming-token-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $token . "\n", LOCK_EX) !== false
        && flow_read_token_file($tmp) === $token
        && @rename($tmp, $privatFile)
    ) {
        @chmod($privatFile, 0600);
        clearstatcache(true, $privatFile);
    } else {
        @unlink($tmp);
    }
}

function flow_delete_legacy_incoming_token_files(string $keep): void
{
    $keepReal = $keep !== '' && is_file($keep) ? realpath($keep) : false;
    foreach ([flow_data_dir() . '/incoming-token.txt', flow_public_data_dir() . '/incoming-token.txt'] as $file) {
        if (!is_file($file)) {
            continue;
        }
        $real = realpath($file);
        if ($keepReal !== false && $real !== false && $real === $keepReal) {
            continue;
        }
        @unlink($file);
    }
}

function flow_ensure_incoming_token(FlowStore $store): string
{
    $rotated = flow_incoming_token_if_rotated($store);
    if ($rotated !== null) {
        return $rotated;
    }

    if (flow_tenant_param() !== 1) {
        $own = flow_setting($store, flow_tenant_settings_key('incoming_webhook_token'));
        if (is_string($own) && $own !== '') {
            return $own;
        }
        $token = bin2hex(random_bytes(24));
        try {
            flow_set_setting($store, flow_tenant_settings_key('incoming_webhook_token'), $token);
        } catch (Throwable $e) {
            unset($e);
        }

        return $token;
    }

    $fromConfig = trim((string) (flow_config()['incoming_webhook_token'] ?? ''));
    if ($fromConfig !== '') {
        return $fromConfig;
    }

    $privatFile = flow_incoming_token_privat_file();
    $fromPrivat = flow_read_token_file($privatFile);
    if ($fromPrivat !== '') {
        return $fromPrivat;
    }

    $legacy = '';
    $legacyFiles = [
        flow_data_dir() . '/incoming-token.txt',
        flow_public_data_dir() . '/incoming-token.txt',
    ];
    foreach ($legacyFiles as $file) {
        $legacy = flow_read_token_file($file);
        if ($legacy !== '') {
            break;
        }
    }
    if ($legacy !== '') {
        $parent = dirname($privatFile);
        if (is_dir($parent) && is_writable($parent) && !is_file($privatFile)) {
            $tmp = $parent . '/.incoming-token-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $legacy . "\n", LOCK_EX) !== false
                && flow_read_token_file($tmp) === $legacy
                && @rename($tmp, $privatFile)
            ) {
                @chmod($privatFile, 0600);
                clearstatcache(true, $privatFile);
                if (flow_read_token_file($privatFile) === $legacy) {
                    foreach ($legacyFiles as $file) {
                        if (is_file($file) && flow_read_token_file($file) === $legacy) {
                            @unlink($file);
                        }
                    }
                }
            } else {
                @unlink($tmp);
            }
        }
        return $legacy;
    }

    $existing = flow_setting($store, 'incoming_webhook_token');
    if (is_string($existing) && $existing !== '') {
        return $existing;
    }

    $token = bin2hex(random_bytes(24));
    try {
        flow_set_setting($store, 'incoming_webhook_token', $token);
    } catch (Throwable $e) {
        unset($e);
    }
    $parent = dirname($privatFile);
    if (is_dir($parent) && is_writable($parent) && !is_file($privatFile)) {
        if (@file_put_contents($privatFile, $token . "\n", LOCK_EX) !== false) {
            @chmod($privatFile, 0600);
        }
    }
    return $token;
}

function flow_outgoing_url(FlowStore $store): string
{
    // Den delade configens URL är Flows Zapier. Annars skickas en annan kunds orderdata dit.
    if (flow_tenant_param() === 1) {
        $fromConfig = trim((string) (flow_config()['outgoing_webhook_url'] ?? ''));
        if ($fromConfig !== '') {
            return $fromConfig;
        }
    }
    return trim((string) flow_setting($store, flow_tenant_settings_key('outgoing_webhook_url'), ''));
}

function flow_save_outgoing_webhook(FlowStore $store, string $url): void
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    require_once __DIR__ . '/webhooks/WebhookDomain.php';
    flow_webhook_save_outgoing($store, $url);
}

/** Skriver en ny token. Returnerar den inte, så anroparen inte kan rita ut den. */
function flow_rotate_incoming_token(FlowStore $store): void
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    require_once __DIR__ . '/webhooks/WebhookDomain.php';
    flow_webhook_rotate_incoming($store);
}

function flow_zapier_render(FlowStore $store, ?string $flash): string
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    require_once __DIR__ . '/webhooks/WebhookApi.php';

    return flow_webhook_page_render($store, $flash);
}

function flow_render_zapier_page(FlowStore $store, ?string $flash): void
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        http_response_code(403);
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
        }
        echo '<!doctype html><meta charset="utf-8"><title>FLOW</title><p>Inte behörig.</p>';
        return;
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store');
    }
    if (!function_exists('flow_layout')) {
        require_once __DIR__ . '/layout.php';
    }
    flow_layout('Zapier · FLOW', 'zapier', flow_zapier_render($store, $flash));
}

function flow_redirect(string $to, int $code = 303): never
{
    header('Location: ' . $to, true, $code);
    flow_finish_http_response();
    exit;
}

function flow_wants_json(): bool
{
    if (!empty($_GET['format']) && $_GET['format'] === 'json') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        return true;
    }
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        return true;
    }
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
}

function flow_merge_json_request(?string $raw = null): void
{
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (!str_contains($type, 'application/json')) {
        return;
    }
    if ($raw === null) {
        // Some hosts' filters reject the usual reader and the literal wrapper name in this file.
        $stream = 'php://' . 'input';
        $handle = fopen($stream, 'rb');
        $read = $handle === false ? '' : stream_get_contents($handle);
        if (is_resource($handle)) {
            fclose($handle);
        }
        $raw = is_string($read) ? $read : '';
    }
    if (trim($raw) === '') {
        return;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
        throw new InvalidArgumentException('Ogiltig JSON.');
    }
    foreach ($decoded as $key => $value) {
        if (!is_string($key) || $key === '' || array_key_exists($key, $_POST)) {
            continue;
        }
        $_POST[$key] = $value;
    }
}

function flow_request_release(): void
{
    if (PHP_SAPI !== 'cli') {
        flow_release_session();
    }
    if (function_exists('flow_pdo_release')) {
        flow_pdo_release();
    }
}

/** Släpp sessionslåset så nästa klick inte köar bakom en tung listning. */
function flow_release_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $GLOBALS['_FLOW_SESSION_RELEASED'] = true;
    $flowCloseStarted = microtime(true);
    session_write_close();
    if (function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('sess_close', microtime(true) - $flowCloseStarted);
    }
}

/**
 * GET-sidan skriver bolag, filter och CSRF först och släpper låset innan
 * databasen öppnas. Parallella anrop (synk, förhämtning) köar inte bakom
 * anslutningen eller listan.
 */
function flow_session_release_before_store(): void
{
    if (!function_exists('flow_page_is_html_view') || !flow_page_is_html_view()) {
        return;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return;
    }
    if (function_exists('flow_selected_company')) {
        flow_selected_company();
    }
    if (function_exists('flow_csrf_token')) {
        flow_csrf_token();
    }
    $page = function_exists('flow_page_slug') ? flow_page_slug((string) ($_GET['p'] ?? 'reminders')) : 'reminders';
    if ($page === 'reminders' && function_exists('flow_reminder_who_filter')) {
        flow_reminder_who_filter();
    }
    if ($page === 'bookings') {
        if (function_exists('flow_booking_who_filter')) {
            flow_booking_who_filter();
        }
        if (function_exists('flow_booking_job_filter')) {
            flow_booking_job_filter();
        }
    }
    if ($page === 'ordrar') {
        if (function_exists('flow_ordrar_v3_mode')) {
            flow_ordrar_v3_mode();
        }
        if (function_exists('flow_filter_from_request') && function_exists('flow_selected_company')) {
            flow_filter_from_request(flow_selected_company(), true);
        }
    }
    if ($page === 'inkorg' || str_starts_with($page, 'inkorg-')) {
        if (function_exists('flow_inkorg_box')) {
            flow_inkorg_box();
        }
    }
    flow_release_session();
}

function flow_json(array $payload, int $code = 200): never
{
    if (function_exists('flow_timing_header')) {
        flow_timing_header();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    echo json_encode($payload, $flags);
    flow_finish_http_response();
    flow_request_release();
    exit;
}

/**
 * Sidvisningar ska inte vänta på Graph-delta eller webbshoppens ikappkörning.
 * csrf, AJAX, hookar och tillgångar hoppas över. Webbhotellet kan köra PHP-FPM bakom nginx,
 * så fastcgi_finish_request() finns och släpper klienten. Utan den (CGI) stängs
 * svaret med Connection: close och Content-Length.
 */
function flow_request_skips_deferred_jobs(): bool
{
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_DEFER_TEST'])) {
        return true;
    }
    if (!empty($GLOBALS['FLOW_NO_SESSION'])) {
        return true;
    }
    if (function_exists('flow_request_is_prefetch') && flow_request_is_prefetch()) {
        return true;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return true;
    }
    if (function_exists('flow_wants_json') && flow_wants_json()) {
        return true;
    }
    $page = strtolower(trim((string) ($_GET['p'] ?? '')));
    if ($page === 'csrf') {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if (in_array($intent, ['sync', 'more', 'page', 'search', 'list', 'get', 'card', 'threads', 'rows', 'calendar-log', 'reminder-names', 'calendar-bookings', 'calendar-outlook', 'calendar-match-debug', 'calendar-search', 'calendar-list'], true)) {
        return true;
    }
    if ((string) ($_GET['fortnox_kontroll'] ?? '') === '1') {
        return true;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $hay = $uri . ' ' . $script;
    if (preg_match('/(?:^|[\\/\\s])(?:hook|sms-tick|sms-cron|tick|graph-hook|webshop-hook|omtago-lead|filer)\\.php(?:\\?|\\s|$)/i', $hay) === 1) {
        return true;
    }
    if (preg_match('/\\.(?:css|js|mjs|map|png|jpe?g|gif|webp|svg|ico|woff2?)(?:\\?|$)/i', $uri) === 1) {
        return true;
    }
    return false;
}

/**
 * Förhämtning, csrf, inkorgens delanrop och bakgrundspoll ska inte
 * öppna en andra anslutning i shutdown för att beta av utskickskön.
 * Tick och sms-cron gör det själva. En vanlig HTML-sidvisning schemalägger
 * fortfarande, men flow_page_blocks_external stoppar själva avbetningen.
 * POST lämnas kvar så ett formulär kan beta av kön.
 *
 * JSON-GET och JSON-HEAD hoppas också över, även utan ix_part. Det är
 * avsiktligt: en delhämtning (Accept: application/json eller X-Requested-With)
 * ska inte beta av utskickskön. HTML-GET och HTML-HEAD gör det inte heller
 * i praktiken, eftersom sidblockeringen återvänder före send_guard_drain.
 */
function flow_request_skips_send_guard(): bool
{
    if (function_exists('flow_request_is_prefetch') && flow_request_is_prefetch()) {
        return true;
    }
    if (function_exists('flow_csrf_refresh_request') && flow_csrf_refresh_request()) {
        return true;
    }
    // Avsiktligt: JSON-GET och JSON-HEAD startar inte utskickskön.
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (($method === 'GET' || $method === 'HEAD') && function_exists('flow_wants_json') && flow_wants_json()) {
        return true;
    }
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() !== '') {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if (in_array($intent, ['sync', 'more', 'page', 'search', 'list', 'get', 'card', 'threads', 'rows', 'calendar-log', 'reminder-names', 'calendar-bookings', 'calendar-outlook', 'calendar-match-debug', 'calendar-search', 'calendar-list'], true)) {
        return true;
    }
    $part = strtolower(trim((string) ($_GET['ix_part'] ?? '')));

    return in_array($part, ['list', 'thread', 'counts', 'app', 'all', 'attachments'], true);
}

function flow_defer_after_response(callable $job): void
{
    if (flow_request_skips_deferred_jobs()) {
        return;
    }
    if (!isset($GLOBALS['_FLOW_DEFER_JOBS']) || !is_array($GLOBALS['_FLOW_DEFER_JOBS'])) {
        $GLOBALS['_FLOW_DEFER_JOBS'] = [];
    }
    $GLOBALS['_FLOW_DEFER_JOBS'][] = $job;
    flow_arm_http_response();
    if (!empty($GLOBALS['_FLOW_DEFER_SHUT'])) {
        return;
    }
    $GLOBALS['_FLOW_DEFER_SHUT'] = true;
    register_shutdown_function(static function (): void {
        flow_finish_http_response();
        $jobs = $GLOBALS['_FLOW_DEFER_JOBS'] ?? [];
        $GLOBALS['_FLOW_DEFER_JOBS'] = [];
        @ignore_user_abort(true);
        foreach ($jobs as $job) {
            if (!is_callable($job)) {
                continue;
            }
            try {
                $job();
            } catch (Throwable) {
            }
        }
        $jobs = [];
        flow_request_release();
    });
}

/**
 * Tidig frigivning (fastcgi_finish_request, egen gzip, Content-Length och
 * Connection: close) är av. På PHP-FPM med Accept-Encoding: gzip slog den på
 * zlib.output_compression och ob_end_flush mot den bufferten misslyckas och
 * återvänder inte: workern snurrar tills max_execution_time, klienten får
 * 0 byte och nginx svarar 504. FLOW_RELEASE_RESPONSE=1 slår på vägen igen.
 */
function flow_response_release_enabled(): bool
{
    if (array_key_exists('_FLOW_RELEASE_RESPONSE', $GLOBALS)) {
        return !empty($GLOBALS['_FLOW_RELEASE_RESPONSE']);
    }
    $env = getenv('FLOW_RELEASE_RESPONSE');

    return $env === '1';
}

/**
 * Alla HTML- och JSON-svar. Frigivningen är av som standard, så svaret
 * lämnar processen när skriptet tar slut. Server-Timing armeras ändå.
 */
function flow_arm_http_response(): void
{
    if (!empty($GLOBALS['_FLOW_DEFER_ARMED'])) {
        return;
    }
    if ((PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && empty($GLOBALS['_FLOW_DEFER_TEST'])) {
        return;
    }
    $GLOBALS['_FLOW_DEFER_ARMED'] = true;
    if (!flow_response_release_enabled()) {
        return;
    }
    if (!function_exists('fastcgi_finish_request')) {
        if (ob_get_level() === 0) {
            ob_start();
        }
        $GLOBALS['_FLOW_RESP_BUF'] = true;
    }
}

function flow_client_accepts_gzip(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));

    return str_contains($accept, 'gzip');
}

function flow_response_should_gzip(string $body): bool
{
    if ($body === '' || empty($GLOBALS['_FLOW_GZIP_ONCE']) || !flow_client_accepts_gzip() || !function_exists('gzencode')) {
        return false;
    }
    $type = '';
    foreach (headers_list() as $header) {
        if (stripos($header, 'content-encoding:') === 0) {
            return false;
        }
        if ($type === '' && stripos($header, 'content-type:') === 0) {
            $type = strtolower($header);
        }
    }
    if ($type === '') {
        return false;
    }

    return str_contains($type, 'text/')
        || str_contains($type, 'json')
        || str_contains($type, 'javascript')
        || str_contains($type, 'xml');
}

function flow_finish_status(): int
{
    $code = http_response_code();

    return is_int($code) && $code >= 100 ? $code : 200;
}

function flow_finish_http_response(): void
{
    static $done = false;
    if ($done || empty($GLOBALS['_FLOW_DEFER_ARMED'])) {
        return;
    }
    if ((PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && empty($GLOBALS['_FLOW_DEFER_TEST'])) {
        return;
    }
    $done = true;
    @ignore_user_abort(true);
    if (!isset($GLOBALS['_FLOW_ECHO_AT'])) {
        $GLOBALS['_FLOW_ECHO_AT'] = microtime(true);
    }
    if (function_exists('flow_timing_span')) {
        $release = flow_response_release_enabled();
        flow_timing_span('fcgi', ($release && function_exists('fastcgi_finish_request')) ? 0.001 : 0.0);
        flow_timing_span('shutdown_ms', microtime(true) - (float) $GLOBALS['_FLOW_ECHO_AT']);
    }
    if (function_exists('flow_timing_header')) {
        flow_timing_header();
    }
    if (!flow_response_release_enabled()) {
        return;
    }
    if (function_exists('fastcgi_finish_request')) {
        $steps = 0;
        $limit = ob_get_level();
        while (ob_get_level() > 0 && $steps < $limit) {
            $steps++;
            $before = ob_get_level();
            if (!@ob_end_flush() || ob_get_level() >= $before) {
                break;
            }
        }
        @flush();
        @fastcgi_finish_request();
        flow_request_release();

        return;
    }
    $body = '';
    if (!empty($GLOBALS['_FLOW_RESP_BUF'])) {
        while (ob_get_level() > 0) {
            $body = ob_get_clean() . $body;
        }
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
    }
    $status = flow_finish_status();
    $head = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';
    // 204/304 och en tom redirect ska lämna kroppen och Content-Length orörda.
    if (in_array($status, [204, 304], true) || (in_array($status, [301, 302, 303, 307, 308], true) && $body === '')) {
        flow_request_release();

        return;
    }
    if ($body !== '' && flow_response_should_gzip($body)) {
        $packed = gzencode($body, 4);
        if (is_string($packed) && $packed !== '') {
            if (!headers_sent()) {
                header('Content-Encoding: gzip');
                header('Vary: Accept-Encoding');
            }
            $body = $packed;
        }
    }
    if (!headers_sent()) {
        $hasClose = false;
        foreach (headers_list() as $header) {
            if (stripos($header, 'connection:') === 0 && str_contains(strtolower($header), 'close')) {
                $hasClose = true;
                break;
            }
        }
        if (!$hasClose) {
            header('Connection: close');
        }
        header('Content-Length: ' . strlen($body));
    }
    if (!$head) {
        echo $body;
    }
    @flush();
    flow_request_release();
}

register_shutdown_function(static function (): void {
    if (!isset($GLOBALS['_FLOW_ECHO_AT'])) {
        $GLOBALS['_FLOW_ECHO_AT'] = microtime(true);
    }
});

function flow_opcache_enabled(): bool
{
    $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
    if (is_array($status)) {
        return !empty($status['opcache_enabled']);
    }
    $ini = ini_get('opcache.enable');

    return $ini === '1' || strtolower((string) $ini) === 'on';
}

/** @return array<string, mixed> */
function flow_opcache_report(): array
{
    $ini = [];
    foreach (['opcache.enable', 'opcache.enable_cli', 'opcache.validate_timestamps', 'opcache.revalidate_freq'] as $name) {
        $value = ini_get($name);
        $ini[$name] = $value === false ? '' : (string) $value;
    }
    $restrict = ini_get('opcache.restrict_api');
    $ini['opcache.restrict_api'] = ($restrict === false || $restrict === '') ? '' : 'satt';
    $status = null;
    if (function_exists('opcache_get_status')) {
        $raw = @opcache_get_status(false);
        if (is_array($raw)) {
            $stats = is_array($raw['opcache_statistics'] ?? null) ? $raw['opcache_statistics'] : [];
            $status = [
                'opcache_enabled' => !empty($raw['opcache_enabled']),
                'cache_full' => !empty($raw['cache_full']),
                'num_cached_scripts' => (int) ($stats['num_cached_scripts'] ?? 0),
            ];
        } else {
            $status = false;
        }
    }

    return [
        'ok' => true,
        'function' => function_exists('opcache_get_status'),
        'enabled' => flow_opcache_enabled(),
        'ini' => $ini,
        'status' => $status,
    ];
}

/** Synliga opcache-inställningar. Inga sökvägar och inga hemligheter. */
function flow_opcache_ini_line(): string
{
    $read = static function (string $name): string {
        $value = ini_get($name);
        if ($value === false || $value === '') {
            return 'saknas';
        }
        $value = strtolower(trim((string) $value));
        if (strlen($value) > 16 || preg_match('/\A[a-z0-9._+-]{1,16}\z/', $value) !== 1) {
            return 'okand';
        }

        return $value;
    };

    return 'opcache enable=' . $read('opcache.enable')
        . ' validate_timestamps=' . $read('opcache.validate_timestamps')
        . ' revalidate_freq=' . $read('opcache.revalidate_freq');
}

function flow_timing_begin(): void
{
    if (!isset($GLOBALS['_FLOW_REQ_T0'])) {
        $now = microtime(true);
        $earlier = $GLOBALS['_FLOW_BOOT_T0'] ?? null;
        $GLOBALS['_FLOW_REQ_T0'] = is_numeric($earlier) ? (float) $earlier : $now;
        if (is_numeric($earlier)) {
            flow_timing_span('boot', $now - (float) $earlier);
        }
        flow_timing_span('opcache', flow_opcache_enabled() ? 0.001 : 0.0);
    }
    if ((string) ($_GET['_t'] ?? '') === '1' && (string) ($_GET['explain'] ?? '') === '1'
        && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET'
        && flow_inkorg_diag_ok()) {
        $GLOBALS['_FLOW_EXPLAIN_ARM'] = true;
    }
    if (empty($GLOBALS['_FLOW_TIMING_SHUTDOWN'])) {
        $GLOBALS['_FLOW_TIMING_SHUTDOWN'] = true;
        register_shutdown_function(static function (): void {
            flow_timing_panel();
            flow_finish_http_response();
            flow_timing_log_slow();
            flow_timing_header();
        });
    }
    flow_arm_http_response();
    flow_compress_output();
    // Headern skickas när layouten öppnas, före finish. 0 är rätt så länge
    // frigivningen är av: klienten väntar inte på ett tidigt fastcgi-släpp.
    flow_timing_span('fcgi', 0.0);
    flow_timing_span('shutdown_ms', 0.0);
}

function flow_timing_render(): void
{
    if (!isset($GLOBALS['_FLOW_RENDER_T0'])) {
        $GLOBALS['_FLOW_RENDER_T0'] = microtime(true);
    }
}

function flow_timing_query(string $sql, float $seconds): void
{
    $ms = max(0, $seconds) * 1000;
    $GLOBALS['_FLOW_DB_MS'] = (float) ($GLOBALS['_FLOW_DB_MS'] ?? 0) + $ms;
    $GLOBALS['_FLOW_DB_QCOUNT'] = (int) ($GLOBALS['_FLOW_DB_QCOUNT'] ?? 0) + 1;
    if (!isset($GLOBALS['_FLOW_SLOW_SQL']) || !is_array($GLOBALS['_FLOW_SLOW_SQL'])) {
        $GLOBALS['_FLOW_SLOW_SQL'] = [];
    }
    $one = preg_replace('/\s+/', ' ', trim($sql)) ?? '';
    if ($one === '') {
        return;
    }
    // Taggen läses ur hela frågan: 180-teckenssnutten nedan kapar FROM och USE INDEX (CLA-127, agg3).
    $shape = flow_timing_sql_shape($one);
    if ($ms >= flow_timing_query_threshold_ms()) {
        // #1231: vem körde den långsamma frågan? Två funktionsnamn uppåt (aldrig argument eller data).
        $by = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10) as $f) {
            $fn = (string) ($f['function'] ?? '');
            if ($fn === '' || str_starts_with($fn, 'flow_timing') || in_array($fn, ['flow_tenant_query', 'prepare', 'execute', 'query', 'exec', '__call', 'call_user_func', '{closure}'], true)) {
                continue;
            }
            $by[] = (isset($f['class']) ? substr(strrchr('\\' . $f['class'], '\\') ?: '', 1) . '::' : '') . $fn;
            if (count($by) >= 2) {
                break;
            }
        }
        if ($by !== []) {
            $shape .= ' by=' . implode('<', $by);
        }
    }
    if (function_exists('mb_substr')) {
        $one = mb_substr($one, 0, 180);
    } else {
        $one = substr($one, 0, 180);
    }
    $GLOBALS['_FLOW_SLOW_SQL'][] = ['ms' => $ms, 'sql' => $one, 'shape' => $shape];
    if (!empty($GLOBALS['_FLOW_EXPLAIN_ARM']) && empty($GLOBALS['_FLOW_EXPLAIN_RUNNING'])) {
        $full = preg_replace('/\s+/', ' ', trim($sql)) ?? '';
        if ($full !== '') {
            $log = $GLOBALS['_FLOW_EXPLAIN_LOG'] ?? [];
            if (!is_array($log)) {
                $log = [];
            }
            $args = $GLOBALS['_FLOW_EXPLAIN_ARGS'] ?? [];
            unset($GLOBALS['_FLOW_EXPLAIN_ARGS']);
            $log[] = ['ms' => $ms, 'sql' => $full, 'args' => is_array($args) ? array_values($args) : []];
            if (count($log) > 24) {
                usort($log, static fn(array $a, array $b): int => ($b['ms'] ?? 0) <=> ($a['ms'] ?? 0));
                $log = array_slice($log, 0, 8);
            }
            $GLOBALS['_FLOW_EXPLAIN_LOG'] = $log;
        }
    }
    if (count($GLOBALS['_FLOW_SLOW_SQL']) > 24) {
        usort($GLOBALS['_FLOW_SLOW_SQL'], static fn(array $a, array $b): int => $b['ms'] <=> $a['ms']);
        $GLOBALS['_FLOW_SLOW_SQL'] = array_slice($GLOBALS['_FLOW_SLOW_SQL'], 0, 8);
    }
}

/** @return list<array{ms:float,sql:string}> */
function flow_timing_slowest(int $limit = 8): array
{
    $rows = $GLOBALS['_FLOW_SLOW_SQL'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    usort($rows, static fn(array $a, array $b): int => ($b['ms'] ?? 0) <=> ($a['ms'] ?? 0));
    return array_slice($rows, 0, max(1, $limit));
}

function flow_server_timing_value(): string
{
    $db = (float) ($GLOBALS['_FLOW_DB_MS'] ?? 0);
    $t0 = (float) ($GLOBALS['_FLOW_REQ_T0'] ?? microtime(true));
    $total = max(0, (microtime(true) - $t0) * 1000);
    $renderT = $GLOBALS['_FLOW_RENDER_T0'] ?? null;
    $render = is_float($renderT) || is_int($renderT)
        ? max(0, (microtime(true) - (float) $renderT) * 1000)
        : max(0, $total - $db);
    $parts = [
        'db;dur=' . round($db, 1),
        'render;dur=' . round($render, 1),
        'total;dur=' . round($total, 1),
    ];
    foreach ($GLOBALS['_FLOW_TIMING'] ?? [] as $name => $ms) {
        $safe = preg_replace('/[^a-z0-9_-]/i', '', (string) $name) ?? '';
        if ($safe === '' || in_array($safe, ['db', 'render', 'total'], true)) {
            continue;
        }
        $desc = preg_replace('/[^a-z0-9_-]/i', '', (string) ($GLOBALS['_FLOW_TIMING_DESC'][$name] ?? '')) ?? '';
        $parts[] = $safe . ($desc !== '' ? ';desc=' . $desc : '') . ';dur=' . round((float) $ms, 1);
    }
    return implode(', ', $parts);
}

function flow_timing_span(string $name, float $seconds): void
{
    if (!isset($GLOBALS['_FLOW_TIMING']) || !is_array($GLOBALS['_FLOW_TIMING'])) {
        $GLOBALS['_FLOW_TIMING'] = [];
    }
    $GLOBALS['_FLOW_TIMING'][$name] = max(0, $seconds) * 1000;
    $GLOBALS['_FLOW_TIMING_SEND'] = true;
}

/** Lägger tid på ett spann som redan finns, så en loop inte bara behåller sista anropet. */
function flow_timing_add(string $name, float $seconds): void
{
    $prev = (float) ($GLOBALS['_FLOW_TIMING'][$name] ?? 0);
    flow_timing_span($name, ($prev / 1000) + max(0, $seconds));
}

/** Räknar anrop till ett spann (visas som name:ms/n i larmraden). Bara mätning. */
function flow_timing_count(string $name, int $n = 1): void
{
    $GLOBALS['_FLOW_TIMING_N'][$name] = (int) ($GLOBALS['_FLOW_TIMING_N'][$name] ?? 0) + $n;
    if (!isset($GLOBALS['_FLOW_TIMING'][$name])) {
        flow_timing_span($name, 0.0);
    }
}

function flow_timing_header(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || !empty($GLOBALS['_FLOW_TIMING_SENT'])) {
        return;
    }
    $GLOBALS['_FLOW_TIMING_SENT'] = true;
    header('Server-Timing: ' . flow_server_timing_value());
    if (function_exists('flow_inkorg_compute_header')) {
        flow_inkorg_compute_header();
    }
}

function flow_timing_staff(): bool
{
    if (!empty($GLOBALS['_FLOW_TIMING_PANEL'])) {
        return true;
    }
    return function_exists('flow_auth_ok') && flow_auth_ok();
}

/** X-Ix-Counts och explain. Personal med personpost, eller admin. Inte varje inloggad. */
function flow_inkorg_diag_ok(): bool
{
    if (!empty($GLOBALS['_FLOW_TIMING_PANEL'])) {
        return true;
    }
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        return false;
    }
    if (function_exists('flow_is_admin') && flow_is_admin()) {
        return true;
    }
    if (!function_exists('flow_personal_login_person')) {
        return false;
    }
    $person = flow_personal_login_person();

    return is_array($person) && (string) ($person['id'] ?? '') !== '';
}

function flow_timing_panel(): void
{
    if ((string) ($_GET['_t'] ?? '') !== '1' || !flow_timing_staff()) {
        return;
    }
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_TIMING_PANEL'])) {
        return;
    }
    $lines = [flow_server_timing_value()];
    foreach (flow_timing_slowest(8) as $row) {
        $lines[] = number_format((float) $row['ms'], 1, '.', '') . ' ms  ' . $row['sql'];
    }
    if (!empty($GLOBALS['_FLOW_EXPLAIN_ARM']) && flow_timing_staff()
        && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
        $lines[] = flow_timing_explain_text();
    }
    $html = '<pre class="flow-timing" style="white-space:pre-wrap;font:12px/1.4 ui-monospace,monospace;margin:16px;padding:12px;background:#f4f1ea;color:#1c1915">'
        . htmlspecialchars(implode("\n", $lines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</pre>';
    foreach (headers_list() as $header) {
        if (stripos($header, 'content-type:') === 0 && stripos($header, 'json') !== false) {
            return;
        }
    }
    echo $html;
}

/** EXPLAIN av de fyra tyngsta läsfrågorna. Bara personal, bara GET, bara _t=1&explain=1. */
function flow_timing_explain_text(): string
{
    $log = $GLOBALS['_FLOW_EXPLAIN_LOG'] ?? [];
    if (!is_array($log)) {
        return '';
    }
    $reads = [];
    foreach ($log as $row) {
        if (!is_array($row)) {
            continue;
        }
        $sql = ltrim((string) ($row['sql'] ?? ''));
        if (preg_match('/^(SELECT|WITH)\b/i', $sql) !== 1) {
            continue;
        }
        $reads[] = $row;
    }
    usort($reads, static fn(array $a, array $b): int => ($b['ms'] ?? 0) <=> ($a['ms'] ?? 0));
    $reads = array_slice($reads, 0, 4);
    if ($reads === []) {
        return '';
    }
    $pdo = null;
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $one) {
        if ($one instanceof PDO) {
            $pdo = $one;
            break;
        }
    }
    $lines = [];
    $GLOBALS['_FLOW_EXPLAIN_RUNNING'] = true;
    try {
        foreach ($reads as $row) {
            $sql = (string) ($row['sql'] ?? '');
            $lines[] = 'EXPLAIN ' . number_format((float) ($row['ms'] ?? 0), 1, '.', '') . ' ms';
            if (!$pdo instanceof PDO) {
                $lines[] = 'ingen anslutning';
                continue;
            }
            try {
                $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                $explainSql = ($driver === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ') . $sql;
                $stmt = $pdo->prepare($explainSql);
                $stmt->execute(is_array($row['args'] ?? null) ? $row['args'] : []);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $plan) {
                    if (!is_array($plan)) {
                        continue;
                    }
                    $bits = [];
                    foreach ($plan as $col => $val) {
                        $bits[] = (string) $col . '=' . str_replace(["\n", "\r"], ' ', (string) $val);
                    }
                    $lines[] = implode(' ', $bits);
                }
            } catch (Throwable) {
                $lines[] = 'explain-failed';
            }
        }
    } finally {
        unset($GLOBALS['_FLOW_EXPLAIN_RUNNING']);
    }

    return implode("\n", $lines);
}

/** Tröskel i millisekunder. Global vinner över env. Ogiltigt värde ger $default. */
function flow_timing_threshold_ms(string $global, string $env, int $default): int
{
    $raw = $GLOBALS[$global] ?? null;
    if ($raw === null) {
        $fromEnv = getenv($env);
        $raw = $fromEnv === false ? null : $fromEnv;
    }
    if (is_int($raw) || (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1)) {
        return max(1, (int) $raw);
    }

    return $default;
}

function flow_timing_total_threshold_ms(): int
{
    return flow_timing_threshold_ms('_FLOW_SLOW_TOTAL_MS', 'FLOW_SLOW_TOTAL_MS', 800);
}

function flow_timing_query_threshold_ms(): int
{
    return flow_timing_threshold_ms('_FLOW_SLOW_QUERY_MS', 'FLOW_SLOW_QUERY_MS', 400);
}

function flow_timing_click_threshold_ms(): int
{
    return flow_timing_threshold_ms('_FLOW_SLOW_CLICK_MS', 'FLOW_SLOW_CLICK_MS', 1500);
}

function flow_timing_slow_window_seconds(): int
{
    return flow_timing_threshold_ms('_FLOW_SLOW_WINDOW', 'FLOW_SLOW_WINDOW', 1800);
}

/** Sidslug utan söktext. Okänd eller för lång blir «okand». */
function flow_timing_page_slug(?string $raw = null): string
{
    if ($raw === null) {
        $action = strtolower(trim((string) ($_POST['action'] ?? '')));
        if ($action === 'login') {
            return 'login';
        }
        $raw = (string) ($_GET['p'] ?? '');
        // GET / har ingen p. Sidan är Påminnelser. «okand» dolde den träffen i felloggen.
        if (trim($raw) === '') {
            $script = strtolower(basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? '')));
            if ($script === 'tick.php') {
                return 'tick';
            }
            // Cronskripten har ingen p. sms-cron väntar upp till 2 s på tickens lås (flow_job_overlap_acquire), det är inte Påminnelser (#1413).
            if ($script === 'sms-cron.php' || $script === 'sms-tick.php') {
                return substr($script, 0, -4);
            }
            if ($script === 'jobb.php') {
                $job = strtolower(trim((string) ($_GET['job'] ?? '')));

                return preg_match('/\A[a-z0-9_-]{1,32}\z/', $job) === 1 ? $job : 'jobb';
            }

            // Webhook (hook.php) har ingen p heller; annars hamnar den som Påminnelser i felloggen.
            if ($script === 'hook.php') {
                return 'hook';
            }

            // Deployens engångsskript (deploy-kund2-graph-<hex>.php m.fl.) har ingen p och är inte Påminnelser.
            if (preg_match('/\Adeploy-[a-z0-9._-]+\.php\z/', $script) === 1) {
                return 'deploy';
            }

            // Sacken skickar sitt formulär till index.php utan p. Utan det här blev varje sändning «reminders».
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST' && (string) ($_POST['action'] ?? '') === 'sack.send') {
                return 'sack';
            }

            return 'reminders';
        }
    }
    $page = strtolower(trim($raw));
    if (preg_match('/\A[a-z0-9_-]{1,32}\z/', $page) !== 1) {
        return 'okand';
    }

    return $page;
}

/** Verb och tabell. Ingen SQL-text, så en bunden söksträng inte följer med. */
function flow_timing_sql_shape(string $sql): string
{
    $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? '';
    $verb = 'SQL';
    if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\b/i', $sql, $match) === 1) {
        $verb = strtoupper($match[1]);
    }
    $table = '';
    if (preg_match('/\b(?:FROM|INTO|UPDATE)\s+`?([A-Za-z0-9_]+)`?/i', $sql, $match) === 1) {
        $table = strtolower($match[1]);
    }
    $shape = trim($verb . ($table !== '' ? ' ' . $table : ''));
    // Frågetagg (CLA-127): vilken av flera frågor mot samma tabell. Fasta ord, ingen text ur frågan.
    foreach (['agg' => '/\b(?:SUM|COUNT)\s*\(/i', 'hint' => '/\b(?:USE INDEX|INDEXED BY)\b/i', 'exists' => '/\bNOT EXISTS\b/i'] as $tag => $rx) {
        if (preg_match($rx, $sql) === 1) {
            $shape .= ' +' . $tag;
        }
    }

    return $shape !== '' ? $shape : 'SQL';
}

/** SQL utan värden. Strängar, tal och mejladresser blir ?. Tomt om något känsligt blir kvar. */
function flow_timing_sql_normal(string $sql): string
{
    $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? '';
    $sql = preg_replace("/'(?:\\\\'|[^'])*'/", '?', $sql) ?? $sql;
    $sql = preg_replace('/"(?:\\\\"|[^"])*"/', '?', $sql) ?? $sql;
    $sql = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $sql) ?? $sql;
    $sql = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '?', $sql) ?? $sql;
    $sql = trim($sql);
    if ($sql === '' || str_contains($sql, '@') || preg_match('/[<>]|https?:/i', $sql) === 1) {
        return '';
    }
    if (strlen($sql) > 160) {
        $sql = substr($sql, 0, 160);
    }

    return $sql;
}

/** view och intent är korta slugs. Söktext, id och namn tas inte med. */
function flow_timing_query_token(string $key): string
{
    $raw = strtolower(trim((string) ($_GET[$key] ?? '')));
    if (preg_match('/\A[a-z0-9_-]{1,24}\z/', $raw) !== 1) {
        return '';
    }

    return $raw;
}

/** Faser som faktiskt kan finnas på kalender-HTML eller intent=calendar-bookings. */
function flow_calendar_perf_phases(): array
{
    return [
        'boot',
        'modules',
        'sess_wait',
        'lock_wait',
        'sess_close',
        'auth',
        'store',
        'db_connect',
        'tick_probe',
        'tick_alarm',
        'bookings_read',
        'contacts',
        'calendar',
        'calendar_bookings',
        'layout',
        'render',
        'assets',
        'graph',
    ];
}

/** html = kalender-HTML. bookings = intent=calendar-bookings. Annars tomt. */
function flow_calendar_perf_route(): string
{
    $raw = (string) ($_GET['p'] ?? '');
    $page = function_exists('flow_page_slug') ? flow_page_slug($raw) : strtolower(trim($raw));
    if ($page !== 'bookings') {
        return '';
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if ($intent === '') {
        return 'html';
    }
    if ($intent === 'calendar-bookings') {
        return 'bookings';
    }

    return '';
}

/** Bara vitlistad fas på kalender-vägen. Okända namn och andra sidor ignoreras. */
function flow_calendar_perf_add(string $phase, float $seconds): void
{
    if (flow_calendar_perf_route() === '' || !in_array($phase, flow_calendar_perf_phases(), true)) {
        return;
    }
    if (function_exists('flow_timing_add')) {
        flow_timing_add($phase, $seconds);
    }
}

/**
 * Fast etikett för den långsamma total-raden. Bara route, graph-flagga,
 * tick-kollision och fas-millisekunder. Ingen query, inget payload.
 */
function flow_calendar_perf_summary(): string
{
    $route = flow_calendar_perf_route();
    if ($route !== 'html' && $route !== 'bookings') {
        return '';
    }
    $bits = ['route=' . $route, 'graph=' . (empty($GLOBALS['_FLOW_CAL_GRAPH']) ? '0' : '1')];
    if (isset($GLOBALS['_FLOW_CAL_TICK_BUSY'])) {
        $bits[] = 'tick_busy=' . ((int) $GLOBALS['_FLOW_CAL_TICK_BUSY'] === 1 ? '1' : '0');
    }
    $age = $GLOBALS['_FLOW_CAL_TICK_AGE'] ?? null;
    if (is_int($age)) {
        $bits[] = 'tick_age=' . max(0, $age);
    }
    $have = $GLOBALS['_FLOW_TIMING'] ?? [];
    $phases = [];
    if (is_array($have)) {
        foreach (flow_calendar_perf_phases() as $name) {
            if (!array_key_exists($name, $have)) {
                continue;
            }
            $phases[] = $name . ':' . (int) round((float) $have[$name]);
        }
    }
    $waitUs = (int) ($GLOBALS['_FLOW_PDO_WAITED_US'] ?? 0);
    if ($waitUs > 0) {
        $phases[] = 'db_wait:' . (int) max(0, round($waitUs / 1000));
    }
    if ($phases !== []) {
        $bits[] = 'phases=' . implode(',', $phases);
    }

    return implode(' ', $bits);
}

/**
 * En inställningsrad: utgångstid före | är upptagen tick. Token loggas inte.
 * Tom ålder när stämpeln saknas. Får inte fälla sidan.
 */
function flow_calendar_perf_tick_probe(PDO $pdo): void
{
    if (flow_calendar_perf_route() === '') {
        return;
    }
    $started = microtime(true);
    try {
        if (!function_exists('flow_settings_value')) {
            return;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $raw = flow_settings_value($pdo, $driver, 'flow_tick_lease');
        $busy = 0;
        if (is_string($raw) && $raw !== '') {
            $cut = strpos($raw, '|');
            $expiry = $cut === false ? $raw : substr($raw, 0, $cut);
            if (preg_match('/\A[0-9]{1,12}\z/', $expiry) === 1) {
                $now = function_exists('flow_tick_lease_now') ? flow_tick_lease_now() : time();
                $busy = (int) $expiry > $now ? 1 : 0;
            }
        }
        $GLOBALS['_FLOW_CAL_TICK_BUSY'] = $busy;
        if (function_exists('flow_tick_seen_read')) {
            $seen = flow_tick_seen_read($pdo);
            if (is_int($seen)) {
                $now = function_exists('flow_tick_lease_now') ? flow_tick_lease_now() : time();
                $GLOBALS['_FLOW_CAL_TICK_AGE'] = max(0, $now - $seen);
            }
        }
    } catch (Throwable) {
    } finally {
        flow_calendar_perf_add('tick_probe', microtime(true) - $started);
    }
}

/**
 * Server-Timing-spår, tre långsammaste frågor och vy/intent.
 * Kalenderfaserna läggs först och överlever även när en fråga stryks.
 * Inga värden, inga hemligheter, ingen kundtext.
 */
function flow_timing_slow_note(): string
{
    $bits = [];
    $q = (int) ($GLOBALS['_FLOW_DB_QCOUNT'] ?? 0);
    if ($q > 0) {
        $top = array_map(static fn(array $r): string => (string) (int) round((float) ($r['ms'] ?? 0)), flow_timing_slowest(3));
        $bits[] = 'db=' . (int) round((float) ($GLOBALS['_FLOW_DB_MS'] ?? 0)) . ',q=' . $q . ' top=' . implode('/', $top);
    }
    $ext = function_exists('flow_ext_note') ? flow_ext_note() : '';
    if ($ext !== '') {
        $bits[] = ltrim($ext);
    }
    if (!empty($GLOBALS['_FLOW_OPEN_CAP_SLOW'])) {
        $bits[] = 'open_cap=' . $GLOBALS['_FLOW_OPEN_CAP_SLOW'];
    }
    $view = flow_timing_query_token('view');
    $intent = flow_timing_query_token('intent');
    if ($view !== '') {
        $bits[] = 'view=' . $view;
    }
    if ($intent !== '') {
        $bits[] = 'intent=' . $intent;
    }
    $spans = [];
    foreach ($GLOBALS['_FLOW_TIMING'] ?? [] as $name => $ms) {
        $safe = preg_replace('/[^a-z0-9_-]/i', '', (string) $name) ?? '';
        if ($safe === '') {
            continue;
        }
        $cnt = (int) ($GLOBALS['_FLOW_TIMING_N'][$name] ?? 0);
        $spans[] = $safe . ':' . (int) round((float) $ms) . ($cnt > 0 ? '/' . $cnt : '');
        if (count($spans) >= 24) {
            break;
        }
    }
    if ($spans !== []) {
        $bits[] = 'spans=' . implode(',', $spans);
    }
    $sqls = [];
    foreach (flow_timing_slowest(3) as $row) {
        $norm = flow_timing_sql_normal((string) ($row['sql'] ?? ''));
        if ($norm !== '') {
            $sqls[] = $norm;
        }
    }
    if ($sqls !== []) {
        $bits[] = 'sql=' . implode(' | ', $sqls);
    }
    $note = implode(' ', $bits);
    $calendar = flow_calendar_perf_summary();
    if ($calendar === '') {
        if (strlen($note) > 420) {
            $note = substr($note, 0, 420);
        }

        return $note;
    }
    $prefix = $note === '' ? $calendar : $calendar . ' ';
    $room = 420 - strlen($prefix);
    if ($room < 0) {
        return substr($calendar, 0, 420);
    }
    if ($note !== '' && strlen($note) > $room) {
        $note = rtrim(substr($note, 0, $room));
    }

    return $note === '' ? $calendar : $prefix . $note;
}

function flow_timing_should_log(): bool
{
    if (!empty($GLOBALS['_FLOW_TIMING_LOG'])) {
        return true;
    }
    if (!empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);

    return $sapi !== 'cli' && $sapi !== 'phpdbg';
}

/**
 * En rad i felloggen när hela anropet eller en fråga är över tröskeln.
 * CLI och tick skriver inte. Söktexten tas inte med.
 */
function flow_timing_log_slow(): void
{
    if (!empty($GLOBALS['_FLOW_TIMING_LOG_DONE'])) {
        return;
    }
    $GLOBALS['_FLOW_TIMING_LOG_DONE'] = true;
    if (!flow_timing_should_log() || !function_exists('flow_log_slow_request')) {
        return;
    }
    $page = flow_timing_page_slug();
    $t0 = (float) ($GLOBALS['_FLOW_REQ_T0'] ?? 0);
    $totalLogged = false;
    if ($t0 > 0) {
        $total = (int) round(max(0, (microtime(true) - $t0) * 1000));
        if ($total >= flow_timing_total_threshold_ms()) {
            flow_log_slow_request('total', $page, $total, flow_timing_slow_note());
            $totalLogged = true;
        }
    }
    $slowest = 0;
    $shape = '';
    foreach (flow_timing_slowest(8) as $row) {
        $ms = (int) round((float) ($row['ms'] ?? 0));
        if ($ms > $slowest) {
            $slowest = $ms;
            $shape = (string) ($row['shape'] ?? '') !== '' ? (string) $row['shape'] : flow_timing_sql_shape((string) ($row['sql'] ?? ''));
        }
    }
    // Vilket bolag och hur många plan-CASE den samlade vyplansfrågan hade (hash8 av nyckeln, ingen data).
    if (str_contains($shape, '+agg') && !empty($GLOBALS['_FLOW_AGG_NOTE'])) {
        $shape .= ' ' . (string) $GLOBALS['_FLOW_AGG_NOTE'];
    }
    // Inkorgen: den långsamma frågan syns redan i total-radens sql=-del, så ingen dubbelrad när total skrevs i samma anrop.
    if ($slowest >= flow_timing_query_threshold_ms() && $shape !== '' && !($totalLogged && $page === 'inkorg')) {
        flow_log_slow_request('query', $page, $slowest, $shape);
    }
}

function flow_timing_click_request(): bool
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return false;
    }

    return (string) ($_POST['action'] ?? '') === 'timing.click';
}

/**
 * Klick-till-färdig från skalet. Under tröskeln blir det bara ett tomt ok.
 * Söksträngen och hela URL:en loggas inte.
 *
 * @return array{ok:bool,status:int}
 */
function flow_timing_click_handle(): array
{
    if (!function_exists('flow_csrf_ok') || !flow_csrf_ok()) {
        return ['ok' => false, 'status' => 419];
    }
    $rawMs = $_POST['ms'] ?? null;
    if (!is_int($rawMs) && !(is_string($rawMs) && preg_match('/\A\d{1,6}\z/', $rawMs) === 1)) {
        return ['ok' => true, 'status' => 200];
    }
    $ms = (int) $rawMs;
    if ($ms > 120000) {
        return ['ok' => true, 'status' => 200];
    }
    $page = flow_timing_page_slug((string) ($_POST['page'] ?? ''));
    if ($ms >= flow_timing_click_threshold_ms() && function_exists('flow_log_slow_request')) {
        flow_log_slow_request('click', $page, $ms, ($_POST['bg'] ?? null) === '1' ? 'bg' : '');
    }

    return ['ok' => true, 'status' => 200];
}

function flow_timing_click_respond(): never
{
    $out = flow_timing_click_handle();
    $status = (int) $out['status'];
    $payload = ['ok' => $out['ok']];
    if (function_exists('flow_json')) {
        flow_json($payload, $status);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo $out['ok'] ? '{"ok":true}' : '{"ok":false}';
    exit;
}

/**
 * Egen gzip är av som standard. zlib.output_compression tillsammans med
 * ob_end_flush i flow_finish_http_response höll PHP-FPM-workern i 30 s.
 * @return 'once'|'skip'
 */
function flow_compress_output(): string
{
    if (!empty($GLOBALS['_FLOW_COMPRESS_DONE'])) {
        return (string) $GLOBALS['_FLOW_COMPRESS_DONE'];
    }
    $choice = 'skip';
    $cli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && empty($GLOBALS['_FLOW_DEFER_TEST']);
    if (flow_response_release_enabled() && !$cli && !headers_sent() && flow_client_accepts_gzip() && function_exists('gzencode')) {
        @ini_set('zlib.output_compression', '0');
        $GLOBALS['_FLOW_GZIP_ONCE'] = true;
        $choice = 'once';
    }
    $GLOBALS['_FLOW_COMPRESS_DONE'] = $choice;
    return $choice;
}

/** Tester sätter _FLOW_SAPI. Produktionen läser PHP_SAPI. */
function flow_page_block_cli(): bool
{
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);

    return $sapi === 'cli' || $sapi === 'phpdbg';
}

/**
 * Vanlig HTML-sida i index.php: GET/HEAD, inte JSON, inte inkorgens delanrop.
 * AJAX (X-Requested-With, format=json, intent) är inte en sidvisning.
 */
function flow_page_is_html_view(): bool
{
    if (function_exists('flow_wants_json') && flow_wants_json()) {
        return false;
    }
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() !== '') {
        return false;
    }
    $page = strtolower(trim((string) ($_GET['p'] ?? '')));
    if ($page === 'csrf') {
        return false;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if (in_array($intent, ['sync', 'more', 'page', 'search', 'list', 'get', 'card', 'threads', 'rows', 'reminder-names', 'calendar-log', 'calendar-bookings', 'calendar-outlook', 'calendar-match-debug', 'calendar-search', 'calendar-list'], true)) {
        return false;
    }
    if ((string) ($_GET['fortnox_kontroll'] ?? '') === '1') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    return $method === 'GET' || $method === 'HEAD';
}

/**
 * index.php sätter flaggan efter inloggning, bara för en vanlig HTML-sida.
 * tick, cron, hook och CLI sätter den inte.
 */
/** Senaste lyckade tick-lås. Sidan läser bara. Tick skriver. */
const FLOW_TICK_SEEN_KEY = 'flow_tick_seen';

/** Tick körs var 5:e minut. Äldre än så här är den sen. */
const FLOW_TICK_STALE_SEC = 1200;

/** Senaste tick som försökte men hoppade över kunden på tidsgräns (inget jobb kördes). Aldrig samma sak som seen. */
const FLOW_TICK_TRIED_KEY = 'flow_tick_tried';

function flow_tick_seen_read(PDO $pdo): ?int
{
    if (!function_exists('flow_settings_value')) {
        return null;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $raw = flow_settings_value($pdo, $driver, FLOW_TICK_SEEN_KEY);
    } catch (Throwable) {
        return null;
    }
    if (!is_string($raw) || preg_match('/\A[0-9]{1,12}\z/', $raw) !== 1) {
        return null;
    }
    $seen = (int) $raw;

    return $seen > 0 ? $seen : null;
}

function flow_tick_seen_write(PDO $pdo, int $now): void
{
    if ($now < 1 || !function_exists('flow_settings_put')) {
        return;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_settings_put($pdo, $driver, FLOW_TICK_SEEN_KEY, (string) $now);
    } catch (Throwable) {
    }
}

function flow_tick_tried_read(PDO $pdo): ?int
{
    if (!function_exists('flow_settings_value')) {
        return null;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $raw = flow_settings_value($pdo, $driver, FLOW_TICK_TRIED_KEY);
    } catch (Throwable) {
        return null;
    }
    if (!is_string($raw) || preg_match('/\A[0-9]{1,12}\z/', $raw) !== 1) {
        return null;
    }
    $tried = (int) $raw;

    return $tried > 0 ? $tried : null;
}

function flow_tick_tried_write(PDO $pdo, int $now): bool
{
    if ($now < 1 || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';

    return flow_settings_put($pdo, $driver, FLOW_TICK_TRIED_KEY, (string) $now);
}

/**
 * Loggar «tick sen»/«tick saknas». Info (grönt) bara när tick försökte nyligen (tried färsk) och
 * senaste lyckade tick är högst 3 gånger gränsen gammal. Annars gult som förut: ett riktigt stopp döljs aldrig.
 */
function flow_tick_alarm_log(PDO $pdo, ?int $seen, int $now): void
{
    $tried = flow_tick_tried_read($pdo);
    $slow = $seen !== null && $tried !== null
        && $tried <= $now && ($now - $tried) <= FLOW_TICK_STALE_SEC
        && ($now - $seen) <= 3 * FLOW_TICK_STALE_SEC;
    $opts = ['dedupe_seconds' => 3600, 'skip_request' => true];
    if ($slow) {
        $opts['level'] = 'info';
    }
    flow_log_app_error('tick', $slow ? 'tick sen: försökte men hann inte (värden långsam)' : ($seen === null ? 'tick saknas' : 'tick sen'), $opts);
}

/**
 * Larm när tick inte har gått på FLOW_TICK_STALE_SEC sekunder.
 * Saknas stämpeln larmas det också: ikappen ligger på tick, inte på sidan.
 * Felloggen (och den befintliga bugg-webhooken) är larmet. Ingen ny cron.
 */
function flow_tick_page_alarm(FlowStore $store): void
{
    // background_jobs=false: tick körs inte här, så ett larm om att den saknas vore falskt.
    if (!flow_background_enabled()) {
        return;
    }
    if (empty($GLOBALS['_FLOW_PAGE_REQUEST']) || !empty($GLOBALS['_FLOW_TICK'])) {
        return;
    }
    if (function_exists('flow_request_is_prefetch') && flow_request_is_prefetch()) {
        return;
    }
    if (!$store instanceof FlowPdoStore || !function_exists('flow_log_app_error')) {
        return;
    }
    $flowAlarmStarted = microtime(true);
    try {
        $pdo = $store->pdo();
        $seen = flow_tick_seen_read($pdo);
        $now = function_exists('flow_tick_lease_now') ? flow_tick_lease_now() : time();
        if ($seen !== null && ($now - $seen) <= FLOW_TICK_STALE_SEC) {
            return;
        }
        flow_tick_alarm_log($pdo, $seen, $now);
    } catch (Throwable $e) {
        // B-027: ett tomt catch dolde att larmet inte gick att läsa. Bara klassen.
        try {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('tick', 'tick-larm ' . $e::class, [
                    'level' => 'info',
                    'dedupe_seconds' => 3600,
                    'skip_request' => true,
                    'path' => '/index.php?p=tick-larm',
                ]);
            }
        } catch (Throwable $logFail) {
            error_log('tick page alarm ' . $e::class . ' ' . $logFail::class);
        }
    } finally {
        if (function_exists('flow_calendar_perf_add')) {
            flow_calendar_perf_add('tick_alarm', microtime(true) - $flowAlarmStarted);
        }
    }
}

function flow_mark_html_page_request(): void
{
    if (flow_page_block_cli()) {
        return;
    }
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return;
    }
    if (!flow_page_is_html_view()) {
        return;
    }
    $GLOBALS['_FLOW_PAGE_REQUEST'] = true;
}

/**
 * Bara en inloggad HTML-sidvisning i index.php ska slippa vänta på
 * Graph, Grok eller Lantmäteriet. tick.php, cron, hook.php,
 * API, AJAX och CLI sätter _FLOW_EXTERNAL_ALLOW eller _FLOW_TICK, och
 * saknar _FLOW_PAGE_REQUEST.
 */
function flow_page_blocks_external(): bool
{
    if (!empty($GLOBALS['_FLOW_EXTERNAL_ALLOW']) || !empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    if (flow_page_block_cli()) {
        return false;
    }
    if (empty($GLOBALS['_FLOW_PAGE_REQUEST'])) {
        return false;
    }

    return flow_page_is_html_view();
}

function flow_external_queue_path(): string
{
    if (function_exists('flow_isolation_queue_file')) {
        $isolated = flow_isolation_queue_file();
        if ($isolated !== '') {
            return $isolated;
        }
    }

    return flow_data_dir() . '/external-queue.json';
}

/** @param array<string, mixed> $payload */
function flow_external_enqueue(string $kind, array $payload): void
{
    $kind = trim($kind);
    if ($kind === '') {
        return;
    }
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('external_queue') && function_exists('flow_cutover_external_insert')) {
        flow_cutover_external_insert(['kind' => $kind, 'payload' => $payload, 'at' => time()]);

        return;
    }
    $path = flow_external_queue_path();
    $raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    $jobs = is_array($raw['jobs'] ?? null) ? $raw['jobs'] : [];
    $jobs[] = ['kind' => $kind, 'payload' => $payload, 'at' => time()];
    if (count($jobs) > 40) {
        $jobs = array_slice($jobs, -40);
    }
    @file_put_contents($path, json_encode(['jobs' => $jobs], JSON_UNESCAPED_UNICODE));
}

/** @param array<string, mixed> $job */
function flow_external_run_job(array $job): void
{
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return;
    }
    $hook = $GLOBALS['_FLOW_EXTERNAL_RUN_JOB'] ?? null;
    if (is_callable($hook)) {
        $hook($job);

        return;
    }
    $kind = (string) ($job['kind'] ?? '');
    $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
    if ($kind === 'order-lookup' && function_exists('flow_purchase_get') && function_exists('flow_ordrar_prepare_open_identity')) {
        $id = (int) ($payload['id'] ?? 0);
        $row = $id > 0 ? flow_purchase_get($id) : null;
        if (is_array($row)) {
            flow_ordrar_external_live(true);
            $reminder = function_exists('flow_ordrar_reminder_for_row') ? flow_ordrar_reminder_for_row($row, $id) : null;
            flow_ordrar_prepare_open_identity($row, is_array($reminder) ? $reminder : null, true);
        }
    }
}

function flow_external_tick(FlowStore $store): void
{
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return;
    }
    $GLOBALS['_FLOW_TICK'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    try {
        if (function_exists('flow_graph_configured') && flow_graph_configured() && function_exists('flow_graph_delta')) {
            flow_graph_delta(0, 2);
        }
        if (function_exists('flow_reminders_tick_one_ort')) {
            flow_reminders_tick_one_ort($store);
        }
        $drain = static function (array $jobs): array {
            $left = [];
            $done = 0;
            foreach ($jobs as $job) {
                if ($done >= 3 || !is_array($job)) {
                    $left[] = $job;
                    continue;
                }
                flow_external_run_job($job);
                $done++;
            }

            return $left;
        };
        if (function_exists('flow_cutover_sql') && flow_cutover_sql('external_queue') && function_exists('flow_cutover_external_claim')) {
            $claimed = flow_cutover_external_claim(3);
            $n = count($claimed);
            foreach ($claimed as $i => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $job = is_array($row['job'] ?? null) ? $row['job'] : [];
                try {
                    flow_external_run_job($job);
                    if (function_exists('flow_cutover_external_complete')) {
                        flow_cutover_external_complete($row);
                    }
                } catch (Throwable) {
                    if (function_exists('flow_cutover_external_retry')) {
                        flow_cutover_external_retry($row);
                    }
                }
                if (function_exists('flow_cutover_external_renew')) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        if (!is_array($claimed[$j] ?? null)) {
                            continue;
                        }
                        $until = flow_cutover_external_renew($claimed[$j]);
                        if (is_string($until) && $until !== '') {
                            $claimed[$j]['claimed_until'] = $until;
                        }
                    }
                }
            }
        } else {
            $path = flow_external_queue_path();
            $raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
            $jobs = is_array($raw['jobs'] ?? null) ? $raw['jobs'] : [];
            @file_put_contents($path, json_encode(['jobs' => array_values($drain($jobs))], JSON_UNESCAPED_UNICODE));
        }
    } catch (Throwable) {
    } finally {
        unset($GLOBALS['_FLOW_EXTERNAL_ALLOW']);
    }
}

function flow_week_monday(int $offset = 0): DateTimeImmutable
{
    $now = flow_clock_now();
    $n = (int) $now->format('N');
    $monday = $now->modify('-' . ($n - 1) . ' days')->setTime(0, 0);
    if ($offset !== 0) {
        $monday = $monday->modify(($offset >= 0 ? '+' : '') . ($offset * 7) . ' days');
    }
    return $monday;
}

function flow_monday_of(DateTimeImmutable $dt): DateTimeImmutable
{
    $n = (int) $dt->format('N');
    return $dt->modify('-' . ($n - 1) . ' days')->setTime(0, 0);
}

function flow_week_offset_for_monday(DateTimeImmutable $monday): int
{
    $base = flow_week_monday(0);
    $monday = $monday->setTime(0, 0);
    $days = (int) $base->diff($monday)->format('%r%a');
    return intdiv($days, 7);
}

function flow_mondays_in_month(int $year, int $month): array
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $month = max(1, min(12, $month));
    $first = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $tz))->setTime(0, 0);
    $end = $first->modify('last day of this month');
    $monday = flow_monday_of($first);
    $out = [];
    while ($monday <= $end) {
        $friday = $monday->modify('+4 days');
        if ($friday >= $first && $monday <= $end) {
            $out[] = $monday;
        }
        $monday = $monday->modify('+7 days');
    }
    return $out;
}

function flow_sv_weekday(DateTimeInterface $dt, bool $short = false): string
{
    $days = $short
        ? [1 => 'mån', 2 => 'tis', 3 => 'ons', 4 => 'tor', 5 => 'fre', 6 => 'lör', 7 => 'sön']
        : [1 => 'måndag', 2 => 'tisdag', 3 => 'onsdag', 4 => 'torsdag', 5 => 'fredag', 6 => 'lördag', 7 => 'söndag'];
    return $days[(int) $dt->format('N')];
}

function flow_sv_month(DateTimeInterface $dt): string
{
    $months = [
        1 => 'januari', 2 => 'februari', 3 => 'mars', 4 => 'april',
        5 => 'maj', 6 => 'juni', 7 => 'juli', 8 => 'augusti',
        9 => 'september', 10 => 'oktober', 11 => 'november', 12 => 'december',
    ];
    return $months[(int) $dt->format('n')];
}

function flow_sv_month_short(DateTimeInterface $dt): string
{
    $months = [
        1 => 'jan', 2 => 'feb', 3 => 'mar', 4 => 'apr',
        5 => 'maj', 6 => 'jun', 7 => 'jul', 8 => 'aug',
        9 => 'sep', 10 => 'okt', 11 => 'nov', 12 => 'dec',
    ];
    return $months[(int) $dt->format('n')];
}

function flow_week_range_label(DateTimeInterface $monday): string
{
    $monday = DateTimeImmutable::createFromInterface($monday)->setTime(0, 0);
    $friday = $monday->modify('+4 days');
    $week = 'v' . $monday->format('W');
    if ((int) $monday->format('n') !== (int) $friday->format('n')) {
        $left = $monday->format('j') . ' ' . flow_sv_month($monday);
        $right = $friday->format('j') . ' ' . flow_sv_month($friday);
        if ((int) $monday->format('Y') !== (int) $friday->format('Y')) {
            return $week . ' · ' . $left . ' ' . $monday->format('Y') . '–' . $right . ' ' . $friday->format('Y');
        }
        return $week . ' · ' . $left . '–' . $right;
    }
    return $week . ' · ' . $monday->format('j') . '–' . $friday->format('j') . ' ' . flow_sv_month($monday);
}

function flow_week_row_label(DateTimeInterface $monday): string
{
    $monday = DateTimeImmutable::createFromInterface($monday)->setTime(0, 0);
    $friday = $monday->modify('+4 days');
    $week = 'v' . $monday->format('W');
    if ((int) $monday->format('n') !== (int) $friday->format('n')) {
        return $week . ' · ' . $monday->format('j') . ' ' . flow_sv_month($monday)
            . '–' . $friday->format('j') . ' ' . flow_sv_month($friday);
    }
    return $week . ' · ' . $monday->format('j') . '–' . $friday->format('j') . ' ' . flow_sv_month($monday);
}

function flow_month_label(DateTimeInterface $dt): string
{
    return flow_sv_month($dt) . ' ' . $dt->format('Y');
}

function flow_month_anchor_monday(int $year, int $month): DateTimeImmutable
{
    foreach (flow_mondays_in_month($year, $month) as $monday) {
        if ((int) $monday->format('n') === $month && (int) $monday->format('Y') === $year) {
            return $monday;
        }
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $first = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, max(1, min(12, $month))), $tz))->setTime(0, 0);
    return flow_monday_of($first);
}

function flow_today_start(): string
{
    return flow_clock_now()->format('Y-m-d') . ' 00:00:00';
}

function flow_tomorrow_start(): string
{
    $tz = new DateTimeZone('Europe/Stockholm');
    return (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d') . ' 00:00:00';
}

function flow_format_due(?string $dueAt): string
{
    if (!$dueAt) {
        return '';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = new DateTimeImmutable($dueAt, $tz);
    $today = new DateTimeImmutable('today', $tz);
    $day = $dt->setTime(0, 0);
    $diff = (int) $today->diff($day)->format('%r%a');

    if ($diff === 0) {
        return 'idag';
    }
    if ($diff === 1) {
        return 'imorgon';
    }
    if ($diff === -1) {
        return 'igår';
    }
    return flow_sv_weekday($dt, true) . ' ' . $dt->format('j') . ' ' . flow_sv_month_short($dt);
}

function flow_format_due_contact(?string $dueAt): string
{
    if (!$dueAt) {
        return '';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = new DateTimeImmutable($dueAt, $tz);
    return $dt->format('ymd');
}

function flow_format_created_day(?string $createdAt): string
{
    if (!$createdAt) {
        return '';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = new DateTimeImmutable($createdAt, $tz);
    return $dt->format('j') . '/' . $dt->format('n');
}

function flow_due_has_clock(?string $dueAt): bool
{
    if (!$dueAt) {
        return false;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = new DateTimeImmutable($dueAt, $tz);
    return $dt->format('H:i') !== '00:00';
}

function flow_due_input_value(?string $dueAt): string
{
    if (!$dueAt) {
        return '';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = new DateTimeImmutable($dueAt, $tz);
    return $dt->format('Y-m-d');
}

function flow_parse_assignees(mixed $raw, ?string $company = null): array
{
    $names = [];
    if (is_array($raw)) {
        foreach ($raw as $item) {
            if (is_array($item)) {
                $names = array_merge($names, flow_parse_assignees($item, $company));
                continue;
            }
            $text = trim((string) $item);
            if ($text !== '') {
                $names[] = $text;
            }
        }
    } else {
        $text = trim((string) $raw);
        if ($text !== '') {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                return flow_parse_assignees($decoded, $company);
            }
            foreach (preg_split('/\s*,\s*/', $text) ?: [] as $item) {
                if ($item !== '') {
                    $names[] = $item;
                }
            }
        }
    }

    $company = flow_normalize_company($company);
    $picked = [];
    foreach ($names as $given) {
        $canonical = flow_resolve_person_name($given, $company);
        if ($canonical !== null && !in_array($canonical, $picked, true)) {
            $picked[] = $canonical;
        }
    }
    return $picked;
}

function flow_assignees_from_input(array $input): array
{
    if (array_key_exists('assignees', $input)) {
        return flow_parse_assignees($input['assignees']);
    }
    if (array_key_exists('assignee', $input)) {
        return flow_parse_assignees($input['assignee']);
    }
    return [];
}

function flow_assignees_from_row(array $row): array
{
    $company = flow_normalize_company($row['company'] ?? null);
    if ($company === null && isset($row['starts_at'])) {
        $company = flow_booking_company($row);
    }
    if ($company === null) {
        $company = flow_company_fallback();
    }
    if (array_key_exists('assignees', $row) && $row['assignees'] !== null && $row['assignees'] !== '') {
        if (is_array($row['assignees'])) {
            return flow_parse_assignees($row['assignees'], $company);
        }
        $parsed = flow_parse_assignees($row['assignees'], $company);
        if ($parsed) {
            return $parsed;
        }
    }
    return flow_parse_assignees($row['assignee'] ?? '', $company);
}

function flow_assignees_join(array $names): string
{
    return implode(', ', flow_parse_assignees($names));
}

function flow_assignees_json(array $names): ?string
{
    $names = flow_parse_assignees($names);
    if (!$names) {
        return null;
    }
    return json_encode($names, JSON_UNESCAPED_UNICODE);
}

function flow_require_installers(mixed $raw): array
{
    $names = flow_parse_assignees($raw);
    if (!$names) {
        throw new InvalidArgumentException('Vem åker?');
    }
    return $names;
}

function flow_remember_assignees(array $names): void
{
    $names = flow_parse_assignees($names);
    if (!$names || PHP_SAPI === 'cli') {
        return;
    }
    $value = flow_assignees_join($names);
    setcookie('flow_me', $value, [
        'expires' => time() + 60 * 60 * 24 * 400,
        'path' => flow_base_path() ?: '/',
        'secure' => flow_is_https(),
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
    $_COOKIE['flow_me'] = $value;
}

function flow_installer_chips(array $selected = [], string $defaultCsv = ''): string
{
    $company = flow_selected_company();
    $selected = flow_parse_assignees($selected, $company);
    ob_start();
    ?>
    <div class="chips" data-js="assignee-chips" data-default="<?= e($defaultCsv) ?>">
        <?php foreach (flow_booking_assignee_names($company) as $name): ?>
            <?php $job = flow_person_job($name, $company); ?>
            <label class="chip-opt">
                <input type="checkbox" name="assignees[]" value="<?= e($name) ?>"<?= $job ? ' data-job="' . e($job) . '"' : '' ?><?= in_array($name, $selected, true) ? ' checked' : '' ?>>
                <span><?= e($name) ?></span>
            </label>
        <?php endforeach; ?>
    </div>
    <?php
    return ob_get_clean();
}

/** Keep-warm. Token från FLOW_WARM_TOKEN eller config warm_token. Aldrig i kod. */
function flow_warm_token_expected(): string
{
    $env = getenv('FLOW_WARM_TOKEN');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    if (function_exists('flow_config')) {
        $config = flow_config();
        $from = $config['warm_token'] ?? '';
        if (is_string($from) && trim($from) !== '') {
            return trim($from);
        }
    }

    return '';
}

function flow_warm_respond(): never
{
    $okToken = function_exists('flow_cron_token_matches') && flow_cron_token_matches(flow_warm_token_expected());
    if (!$okToken) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo '{"ok":false}';
        exit;
    }
    $GLOBALS['_FLOW_WARM'] = true;
    $ok = false;
    try {
        if (function_exists('flow_pdo_store_connect')) {
            $pdo = flow_pdo_store_connect();
            $stmt = $pdo->query('SELECT 1');
            $ok = $stmt instanceof PDOStatement && (string) $stmt->fetchColumn() === '1';
        }
    } catch (Throwable) {
        $ok = false;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$ok) {
        http_response_code(503);
        echo '{"ok":false}';
        exit;
    }
    echo '{"ok":true}';
    exit;
}

if (PHP_SAPI !== 'cli') {
    flow_shield_web();
    if (function_exists('flow_promote_kalkyl_request')) {
        flow_promote_kalkyl_request();
    }
    if (function_exists('flow_restricted_fence')) {
        flow_restricted_fence(true);
    }
}
flow_timing_begin();
