<?php

declare(strict_types=1);

// Markerar frontkontrollern. src/shield.php läser den för CSP-undantaget på nyhetsbrevseditorns rutt.
define('FLOW_APP_FRONT', true);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('app');
}

require_once __DIR__ . '/src/public_host.php';
flow_www_redirect_if_needed();

require_once __DIR__ . '/src/flowstack_root_redirect.php';
flow_flowstack_root_redirect_if_marked(__DIR__);

$flowBootClock = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
$GLOBALS['_FLOW_BOOT_T0'] = is_numeric($flowBootClock) ? (float) $flowBootClock : microtime(true);

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

// Graph-validering och notiser. Webbhotellet släpper tom User-Agent hit, inte till graph-hook.php.
// Filen lämnas kvar. En trasig eller saknad graph-hook.php får inte stoppa inloggningen.
if ((string) ($_GET['graph_hook'] ?? '') === '1') {
    $flowGraphHook = __DIR__ . '/graph-hook.php';
    if (is_file($flowGraphHook) && is_readable($flowGraphHook)) {
        require $flowGraphHook;
    }
    exit;
}

require_once __DIR__ . '/src/shield.php';

// Nginx-värdar ignorerar .htaccess. /bokning/ är en katalog utan körd
// index, så anropet landar här som kampanjsidan om vi inte styr om.
$flowUriPath = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'));
if (flow_request_is_bokning_index($flowUriPath)) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Location: ' . flow_bokning_apex_target(), true, 302);
    exit;
}

// /fullmakt/s/{token} finns inte som fil och hamnar här.
// Kundlänken ska öppna signeringen utan kampanjkod.
if (preg_match('#^/fullmakt/s/([A-Za-z0-9_-]+)/?$#', $flowUriPath, $flowFullmaktMatch) === 1) {
    $_GET['token'] = $flowFullmaktMatch[1];
    require __DIR__ . '/fullmakt/sign.php';
    exit;
}
if (preg_match('#^/fullmakt/tack/?$#', $flowUriPath) === 1) {
    require __DIR__ . '/fullmakt/tack.php';
    exit;
}
if (preg_match('#^/fullmakt/pdf\.php$#', $flowUriPath) === 1) {
    require __DIR__ . '/fullmakt/pdf.php';
    exit;
}
if ($flowUriPath === '/fullmakt' || $flowUriPath === '/fullmakt/') {
    require __DIR__ . '/fullmakt/index.php';
    exit;
}

// Läsande fellogg för agenter (Bearer-token, ingen session). Svarar och avslutar före inloggningen.
require_once __DIR__ . '/src/fellogg_api.php';
flow_fellogg_api_prepare();
if (is_file(__DIR__ . '/src/flow_status_api.php')) { require_once __DIR__ . '/src/flow_status_api.php'; if (function_exists('flow_flow_status_api_prepare')) { flow_flow_status_api_prepare(); } }
if (is_file(__DIR__ . '/src/klicktest_api.php')) { require_once __DIR__ . '/src/klicktest_api.php'; if (function_exists('flow_klicktest_api_prepare')) { flow_klicktest_api_prepare(); } }
require_once __DIR__ . '/src/kund_ics_api.php';
flow_kund_ics_prepare();
require_once __DIR__ . '/src/bootstrap.php';
flow_fellogg_api_enforce();
if (function_exists('flow_flow_status_api_enforce')) { flow_flow_status_api_enforce(); }
if (function_exists('flow_klicktest_api_enforce')) { flow_klicktest_api_enforce(); }
flow_kund_ics_enforce();
$flowDeferPageModules = function_exists('flow_view_cache_defer_modules') && flow_view_cache_defer_modules();
if (!$flowDeferPageModules) {
    flow_bootstrap_load_page_modules();
}
require_once __DIR__ . '/src/layout.php';
flow_timing_begin();

if (flow_csrf_refresh_request() && function_exists('flow_auth_ok') && flow_auth_ok()) {
    try {
        flow_csrf_refresh_respond();
    } catch (Throwable $e) {
        $busy = $e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e));
        if ($busy && function_exists('flow_pdo_busy_response')) {
            flow_pdo_busy_response($e);
        }
        http_response_code($busy ? 503 : 500);
        header('Content-Type: application/json; charset=utf-8');
        $public = function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.';
        echo json_encode(['ok' => false, 'error' => $public], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

try {
    if (flow_inkorg_ix_part() !== '') {
        $store = flow_inkorg_part_enter();
    } else {
    flow_boot_session();
    if (($_GET['p'] ?? '') === 'manifest') {
        flow_brand_manifest_respond();
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'logout') {
        if (flow_csrf_ok()) {
            flow_auth_logout();
            flow_redirect(flow_url('index.php'));
        }
    }
    $flowAuthStarted = microtime(true);
    flow_gate();
    if (function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('auth', microtime(true) - $flowAuthStarted);
    }
    if (function_exists('flow_timing_click_request') && flow_timing_click_request()) {
        flow_timing_click_respond();
    }
    $flowPrefetch = function_exists('flow_request_is_prefetch') && flow_request_is_prefetch();
    if (function_exists('flow_auth_ok') && flow_auth_ok() && flow_background_enabled() && function_exists('flow_send_guard_schedule') && !flow_request_skips_send_guard()) {
        flow_send_guard_schedule();
    }
    if (function_exists('flow_auth_ok') && flow_auth_ok() && function_exists('flow_mail_queue_schedule_fallback') && !$flowPrefetch) {
        flow_mail_queue_schedule_fallback();
    }
    if ($flowPrefetch && PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        // Förhämtning får inte byta Inkorgs kontor. Bolaget i adressen
        // skrivs inte i sessionen innan den stängs.
        $flowPrefetchClose = microtime(true);
        session_write_close();
        if (function_exists('flow_calendar_perf_add')) {
            flow_calendar_perf_add('sess_close', microtime(true) - $flowPrefetchClose);
        }
    }
    // Uppskjuten kalender släpper låset innan butik och skal-stämpel.
    // Bolag och CSRF finns i kärnan. Bokningsfiltren skriver inte sessionen.
    $flowReleaseBeforeStore = empty($flowDeferPageModules)
        || flow_page_slug((string) ($_GET['p'] ?? '')) === 'bookings';
    if ($flowReleaseBeforeStore && function_exists('flow_session_release_before_store')) {
        flow_session_release_before_store();
    }
    $flowStoreStarted = microtime(true);
    $store = flow_boot_store();
    if (function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('store', microtime(true) - $flowStoreStarted);
    }
    $flowRecheckStarted = microtime(true);
    if (function_exists('flow_auth_recheck_or_login') && !flow_auth_recheck_or_login()) {
        flow_render_login(null, 0);
        exit;
    }
    if (function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('auth', microtime(true) - $flowRecheckStarted);
    }
    flow_mark_html_page_request();
    if (function_exists('flow_tick_page_alarm')) {
        flow_tick_page_alarm($store);
    }
    if ($store instanceof FlowPdoStore && function_exists('flow_calendar_perf_tick_probe')) {
        try {
            flow_calendar_perf_tick_probe($store->pdo());
        } catch (Throwable) {
        }
    }
    if (!empty($flowDeferPageModules) && function_exists('flow_view_cache_serve') && flow_view_cache_serve($store)) {
        exit;
    }
    }
} catch (Throwable $e) {
    $busy = $e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e));
    if ($busy && function_exists('flow_pdo_busy_response')) {
        flow_pdo_busy_response($e);
    }
    http_response_code($busy ? 503 : 500);
    header('Content-Type: text/html; charset=utf-8');
    if (function_exists('flow_log_uncaught')) {
        flow_log_uncaught('app', $e);
    } elseif (function_exists('flow_log_app_error')) {
        flow_log_app_error('app', $e->getMessage());
    }
    $public = function_exists('flow_public_error_text') ? flow_public_error_text($e) : ($busy ? $e->getMessage() : 'Något gick fel.');
    if ($busy && function_exists('flow_wants_json') && flow_wants_json()) {
        flow_json(['ok' => false, 'error' => $public], 503);
    }
    $flowErrTitle = function_exists('flow_brand_title') ? flow_brand_title('FLOW') : 'FLOW';
    echo '<!doctype html><meta charset="utf-8"><title>' . htmlspecialchars($flowErrTitle, ENT_QUOTES, 'UTF-8') . '</title><p>' . htmlspecialchars($public, ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}

if (!empty($flowDeferPageModules)) {
    flow_bootstrap_load_page_modules();
    if (function_exists('flow_session_release_before_store')) {
        flow_session_release_before_store();
    }
}

$flowHome = 'reminders';
if (!isset($_GET['p'])) {
    $flowHome = function_exists('flow_app_home_slug') ? flow_app_home_slug() : 'reminders';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { // POST utan p= (formulär, utloggning) behåller sin sida som förut
        require_once __DIR__ . '/src/dashboard.php';
        $flowHome = flow_dashboard_start_on() ? 'oversikt' : $flowHome; // kärnkund startar på Översikten; Flow och begränsad roll oförändrat
    }
}
$page = flow_page_slug((string) ($_GET['p'] ?? $flowHome));
if ($page === 'reminders' || $page === 'reminder') {
    // Påminnelsesidan gör aldrig synkrona Lantmäteri-anrop i requesten (helsida, alla intents och POST-åtgärder).
    $GLOBALS['_FLOW_LM_FOREGROUND_MAX'] = 0;
    $GLOBALS['_FLOW_LM_PAGE_NO_SYNC'] = true;
}
if ($page === 'inkorg') {
    // Inkorgssidan (helsida, ix_part, POST) väntar aldrig på ArcGIS eller Grok: adressuppslaget körs efter svaret (flow_address_inkorg_defer_register).
    $GLOBALS['_FLOW_INKORG_PAGE_NO_SYNC_ADDRESS'] = true;
}
if (!isset($_GET['p']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $flowHome !== 'reminders') {
    header('Location: ' . flow_url('index.php?p=' . $flowHome), true, 302);
    exit;
}
if (is_file(__DIR__ . '/src/flow/jordtag/jordtag.php')) { require_once __DIR__ . '/src/flow/jordtag/jordtag.php'; if (function_exists('flow_jordtag_route')) { flow_jordtag_route($page); } }
flow_ext_flush_modules(); // kundens kodfiler (kroken modules) när tenant är bestämd
flow_ext_page_route($page); // kundens egna sidor (kroken pages), annars oförändrat
if (function_exists('flow_app_page_module')) {
    $flowMod = flow_app_page_module($page);
    if ($flowMod !== null && !flow_app_module_on($flowMod)) {
        flow_app_module_off_page();
    }
    flow_app_settings_route($page);
}
// AI-medarbetaren (steg 1): 404 när flaggan är av, 403 för icke-admin. Tenant, CSRF och PRG sköts i rutten.
if ($page === 'ai-medarbetare') {
    require_once __DIR__ . '/src/ai/AiRoute.php';
    flow_ai_route();
}
// CTAstack är borttaget. Gamla länkar och bokmärken går till appens start.
if ($page === 'ctastack') {
    flow_redirect(flow_tab_url(flow_app_home_slug()), 302);
}
// Globalt sök: bara kund med reglaget på (Flow har det av och skickas till Påminnelser).
if ($page === 'sok') {
    require_once __DIR__ . '/src/sok/SokPage.php';
    sok_route($page);
}
// CRM (kund ≠ 1): den egna sidan är borttagen, gamla länkar (GET) går till Kontakter. POST crm.set_relation hanteras längre ned. Kund 1 faller igenom som en okänd sida.
if ($page === 'crm' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && flow_tenant_param() !== 1 && !flow_restricted_is_limited()) { // efter flow_gate (inloggning + begränsad roll)
    require_once __DIR__ . '/src/crm/CrmRedirect.php';
    flow_redirect(crm_legacy_redirect_url($_GET), 302);
}
// Sälj & drift: en blank menylänk (bara p och co) till påminnelsesidan öppnar fliken Affärer först. Alla länkar med v, open, q, intent mm går som förut till Påminnelser.
if ($page === 'reminders' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    require_once __DIR__ . '/src/deals.php';
    $flowDealsTo = flow_deals_landing_redirect($_GET);
    if ($flowDealsTo !== null) {
        flow_redirect($flowDealsTo, 302);
    }
}
// Översikt (kort per modul bakom loggan) och Att göra: gäller alla kunder utom begränsad roll (Att göra: bara kärnkund, se dashboard_route).
// in_array i stället för === 'attgora': bootstrap_pages_narrow2_test skannar index.php efter sidnamn och kräver dem i bootstrap-listorna.
if (in_array($page, ['oversikt', 'attgora'], true)) {
    require_once __DIR__ . '/src/dashboard.php';
    dashboard_route($page);
}
// Salestack är borttaget. Kund utan egen orderkod (kroken order_flow) har ingen Ordrar-sida: samma sak visas i Administrativt flöde (p=flode). Tydlig «avstängd»-sida i stället för tyst omdirigering.
if ($page === 'ordrar' && !flow_ext_has('order_flow')) {
    flow_app_module_off_page('Ordrar är inte påslaget för den här kunden. Administrativt flöde visar samma vy.');
}
flow_ext_page_route_any($page); // kundens egna sidor med alla metoder (kroken page_routes, t.ex. Super Flow Admin i kunder/flowstack/)
if ($page === 'kunder' || $page === 'matning' || $page === 'swish-utbetalning') { // reserverade slugar: ingen kund med krok för dem → 404, så kärnan inte avslöjar sidorna
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    exit;
}
if ($page === 'fnxsandlada') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}
// Externa tilläggssidor som inte ingår i standardutgåvan ger 404.
if (in_array($page, ['pp-bokning', 'planering', 'flyttoffert', 'forfragan', 'pp-oversikt', 'jobbkort', 'attest', 'fakturor', 'fakturalogg', 'tidrapport', 'pp-import'], true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    exit;
}
$flowPostAction = (string) ($_POST['action'] ?? '');
if (function_exists('flow_flow_only_guard')) {
    flow_flow_only_guard(); // försvar på djupet: Flows kalkyl och offert.* nekas för andra tenanter
}
if ($page === 'inkorg-bilaga' && function_exists('flow_inkorg_attachment_dispatch')) {
    flow_inkorg_attachment_dispatch((string) ($_GET['m'] ?? ''), (int) ($_GET['n'] ?? -1), (string) ($_GET['a'] ?? ''), (string) ($_GET['t'] ?? ''));
    exit;
}
$flash = null;
$error = null;

flow_ext_page_handler_route($page); // kundens sida med handler (krok pages): Manuell order och de gamla adresserna för Flow, annars ingenting

if ($page === 'inkorg-kontakter') {
    flow_redirect(flow_url('index.php?p=kontakter'), 302);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    flow_fatal_json_guard(); // fatalfel i en POST: rad i felloggen och JSON i stället för 500 utan kropp
}

function flow_index_esign_post(string $page): void
{
    $flowEsignAction = (string) ($_POST['action'] ?? '');
    $flowEsignUpload = $page === 'fullmakter' && isset($_FILES['pdf']);
    if ($page === 'fullmakter' && ($flowEsignUpload || str_starts_with($flowEsignAction, 'esign.'))) {
        require_once __DIR__ . '/src/esign.php';
        flow_esign_http_post();
    }
}

// Administrativt flöde: egen POST-väg (kopia av Ordrar, src/adminflode/AdminFlodePage.php). Flows POST-väg nedan körs inte för sidan.
if ($page === 'flode' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_once __DIR__ . '/src/adminflode/AdminFlodePage.php';
    af_flode_post($store, $page, $flash, $error);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page !== 'flode') {
    flow_index_esign_post($page);
    $action = '';
    try {
        flow_merge_json_request();
        flow_require_csrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'nav.pref') { // menyval (meny v1): favorit/dold per användare eller företag, src/nav_prefs.php
            require_once __DIR__ . '/src/nav_prefs.php';
            $navStatus = flow_nav_pref_handle_post($_POST);
            if ($navStatus === 303) {
                flow_redirect(flow_tab_url('links'), 303);
            }
            http_response_code($navStatus);
            echo $navStatus === 403 ? 'Bara admin kan sätta företagets standard.' : ($navStatus === 404 ? 'Sidan finns inte.' : 'Kunde inte spara.');
            return;
        }
        if ($action === 'fel.purge') { // bara plattformsscope (app.example.com); annars 404 och ingenting raderas
            if (!is_file(__DIR__ . '/src/platform_status/PlatformStatusDomain.php')) { http_response_code(404); echo 'Sidan finns inte.'; return; } require_once __DIR__ . '/src/platform_status/PlatformStatusDomain.php';
            if (!flow_fellogg_purge_allowed()) {
                http_response_code(404);
                echo 'Sidan finns inte.';
                return;
            }
            $purged = flow_fellogg_purge_handle('POST', $_POST);
            flow_redirect(flow_url('index.php?p=fel&flik=logg&rensat=' . $purged['deleted']), 303);
        }
        if ($action === 'fel.google_nyckel') { // Testa Google-nyckel (token-utbyte, key_probe.php): bara plattformsscope; annars 404 och inget anrop
            if (!is_file(__DIR__ . '/src/platform_status/PlatformStatusDomain.php')) { http_response_code(404); echo 'Sidan finns inte.'; return; } require_once __DIR__ . '/src/platform_status/PlatformStatusDomain.php';
            if (!flow_fellogg_purge_allowed()) {
                http_response_code(404);
                echo 'Sidan finns inte.';
                return;
            }
            require_once __DIR__ . '/src/mail_google/key_probe.php';
            $probed = flow_google_key_probe_handle('POST');
            flow_redirect(flow_url('index.php?p=fel&flik=logg&gnyckel=' . $probed['code']), 303);
        }
        if ($action === 'demo.reset') {
            require_once __DIR__ . '/src/demo_data.php'; // Återställ demodata (tenant 3 i den öppna demon), docs/DEMO.md
            flow_demo_data_handle_reset($store);
        }
        flow_bootstrap_load_action_modules($action); flow_ext_flush_modules();
        $flowOfferActions = ['offert.enable', 'offert.test_preview', 'offert.test_send', 'offert.test_send_one', 'offert.backfill_preview', 'offert.backfill_send', 'offert.mall_spara', 'offert.mall_aterstall', 'offert.mall_version', 'offert.mall_fil', 'offert.mall_dolj', 'offert.mall_aterfil', 'offert.mall_forhands'];
        if (in_array($action, $flowOfferActions, true)) {
            flow_utskick_handle_offer_post();
        }
        if ($action === 'reminder.tap') {
            flow_release_session();
        }
        $flash = flow_handle_action($store, $action);
        if (!in_array($action, ['ordrar.delete', 'ordrar.owner_delete', 'ordrar.natbolag_forslag', 'ordrar.anteckning_spara', 'ordrar.anteckning_radera'], true) && str_starts_with($action, 'ordrar.') && function_exists('flow_ordrar_repair_saved')) {
            $repairId = 0;
            $purchaseNow = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
            if (is_array($purchaseNow)) {
                $repairId = (int) ($purchaseNow['reminder_id'] ?? 0);
            }
            if ($repairId <= 0) {
                $repairId = (int) ($_POST['id'] ?? 0);
            }
            try {
                $repaired = flow_ordrar_repair_saved($repairId);
                if (is_array($repaired)) {
                    $GLOBALS['_FLOW_LAST_PURCHASE'] = $repaired;
                    $GLOBALS['_FLOW_LAST_ROW'] = $repaired;
                }
            } catch (Throwable) {
            }
        }
        if (flow_wants_json()) {
            if (in_array($action, ['ordrar.anteckning_spara', 'ordrar.anteckning_radera'], true)) {
                // Anteckningar: svaret bär det omritade kortet, ingen full omladdning.
                flow_json(['ok' => true, 'flash' => $flash, 'card' => (string) ($GLOBALS['_FLOW_ONOTE_CARD'] ?? '')]);
            }
            if (in_array($action, ['order.fastighet_refresh', 'order.fastighet_undo', 'order.find', 'order.fastighet_suggest', 'order.fastighet_preview', 'order.fastighet_save', 'order.fastighet_manual', 'order.fastighet_enqueue', 'order.fastighet_kick', 'ordrar.owner_pick_align', 'ordrar.owner_delete', 'ordrar.natbolag_forslag'], true)) {
                $payload = $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] ?? ['ok' => false, 'error' => 'Inget svar.'];
                if (!is_array($payload)) {
                    $payload = ['ok' => false, 'error' => 'Inget svar.'];
                }
                $status = (int) ($payload['status'] ?? 200);
                unset($payload['status']);
                if (function_exists('flow_fastighet_scrub_public')) {
                    $scrubbed = flow_fastighet_scrub_public($payload);
                    if (is_array($scrubbed)) {
                        $payload = $scrubbed;
                    }
                }
                // Rutorna som visar orderdata ritas om på sidan direkt (flowOrderChanged). Ren läsning, samma behörighet som sidan.
                if ($status === 200 && ($payload['ok'] ?? false) === true && (int) ($payload['dry'] ?? 0) === 0
                    && in_array($action, ['order.fastighet_refresh', 'order.fastighet_undo', 'order.fastighet_save', 'order.fastighet_manual', 'order.fastighet_enqueue', 'order.fastighet_kick', 'ordrar.owner_pick_align'], true)
                    && function_exists('flow_order_panels')) {
                    $panelsId = (int) ($payload['order_id'] ?? $_POST['order_id'] ?? $_POST['id'] ?? 0);
                    // Även written=0 (oförändrat eller redan skrivet av workern): sidan ska ändå ritas om utan Uppdatera.
                    $panels = $panelsId > 0 ? flow_order_panels($panelsId) : [];
                    if ($panels !== []) {
                        $payload['panels'] = $panels;
                    }
                }
                flow_json($payload, $status);
            }
            if (str_starts_with($action, 'ordrar.') && function_exists('flow_ordrar_external_live')) {
                flow_ordrar_external_live(false);
            }
            if ($action === 'inkorg.send_quote' && is_array($GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM'] ?? null)) {
                // Affärsvarning på manuell Skicka: inget skickat, knappen frågar och postar igen med confirm_override=1.
                $ask = $GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM'];
                unset($GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM']);
                flow_json(['ok' => true, 'needs_confirm' => true, 'sent' => false, 'reason' => (string) ($ask['reason'] ?? ''), 'message' => (string) ($ask['message'] ?? '')]);
            }
            $last = $GLOBALS['_FLOW_LAST_ROW'] ?? null;
            $payload = ['ok' => true, 'row' => $last];
            if ($action === 'inkorg.send_quote') {
                // Knappen i kundkortet visar beskedet under offertknapparna.
                $payload['flash'] = $flash;
                $payload['sent'] = (string) ($_POST['dry'] ?? '1') === '0' && preg_match('/^Offert(?:en)? skickad/u', $flash) === 1;
            }
            if ($action === 'kontakter.save' || (str_starts_with($action, 'ordrar.') && (string) ($_POST['v3'] ?? '') === '1')) {
                // Kontakter och nya Ordrar visar beskedet som toast.
                $payload['flash'] = $flash;
            }
            if (str_starts_with($action, 'ordrar.') && (string) ($_POST['v3'] ?? '') === '1' && (string) ($_POST['panels'] ?? '') === '1'
                && is_array($last) && function_exists('flow_order_panels')) {
                // Klienten ber om uppdaterade rutor (flowOrderChanged) efter en sparning som inte river sidan.
                $panels = flow_order_panels((int) ($last['reminder_id'] ?? 0));
                if ($panels !== []) {
                    $payload['panels'] = $panels;
                }
            }
            if ($action === 'ordrar.objekt' && is_array($last)) {
                // N-53: orörda fält fylls från Kontakter (enda källan), aldrig från orderns kopia.
                $payload['contact'] = flow_ordrar_objekt_contact_fill($last);
            }
            if ($action === 'ordrar.nasta' && is_array($last)) {
                $payload = array_merge($payload, flow_ordrar_ajax_nasta_payload($last, $flash));
            } elseif (in_array($action, ['ordrar.spara', 'ordrar.slutfor', 'ordrar.fortnox_utan_bokning'], true) && is_array($last)) {
                $stop = 'bekrafta';
                if ($action === 'ordrar.slutfor' || $action === 'ordrar.fortnox_utan_bokning') {
                    $stop = (flow_ordrar_is_booked($last) || flow_ordrar_fakturering_done($last) || trim((string) ($last['fortnox_order'] ?? '')) !== '')
                        ? 'fakturering'
                        : 'bekrafta';
                }
                $payload = array_merge($payload, flow_ordrar_ajax_kind_payload($last, $stop, $flash));
            } elseif ($action === 'ordrar.solkoll' && is_array($last)) {
                $payload['status'] = $flash !== '' ? $flash : 'Solkoll klart.';
                $payload['stop'] = 'orderrader';
                $payload['solkoll_html'] = flow_solkoll_card_html($last, (string) ($last['company'] ?? flow_selected_company()), (int) ($last['reminder_id'] ?? 0));
            } elseif ($action === 'ordrar.orderrader' && is_array($last)) {
                $payload['status'] = $flash !== '' ? $flash : 'Sparad.';
                $payload['stop'] = 'orderrader';
            } elseif ($action === 'ordrar.install_note' && is_array($last)) {
                $payload['status'] = $flash !== '' ? $flash : 'Sparad.';
                $payload['stop'] = 'bekrafta';
            } elseif (in_array($action, ['ordrar.boka', 'ordrar.bestall', 'ordrar.bestall_steg', 'ordrar.boka_bestall', 'ordrar.advance', 'ordrar.fullmakt_resend', 'ordrar.fullmakt_ny', 'ordrar.foranmalan_resend', 'ordrar.seom_customer_send', 'ordrar.branch_alp_send', 'ordrar.branch_alp_mail_resend', 'ordrar.seom_esign_create', 'ordrar.seom_esign_send', 'ordrar.seom_esign_test', 'ordrar.seom_esign_test_send', 'ordrar.seom_esign_test_discard', 'ordrar.vad', 'ordrar.fakturering', 'ordrar.payout_retry', 'ordrar.fortnox_uppdatera', 'ordrar.fortnox_ersatt'], true) && is_array($last)) {
                $from = trim((string) ($_POST['from'] ?? ''));
                if ($action === 'ordrar.advance') {
                    $stop = flow_ordrar_solar_next_stop($last, $from !== '' ? $from : 'boka');
                } elseif ($action === 'ordrar.fullmakt_resend' || $action === 'ordrar.fullmakt_ny') {
                    $stop = ($from === 'boka_bestall' || $from === 'bestall' || $from === 'eon') ? $from : 'eon';
                } elseif ($action === 'ordrar.branch_alp_send' || $action === 'ordrar.branch_alp_mail_resend') {
                    $stop = 'eon';
                } elseif ($action === 'ordrar.foranmalan_resend' || $action === 'ordrar.seom_customer_send' || str_starts_with($action, 'ordrar.seom_esign_')) {
                    $stop = 'eon';
                } elseif ($action === 'ordrar.boka_bestall') {
                    if (flow_ordrar_wants_advance($_POST) && flow_ordrar_is_booked($last) && flow_ordrar_bestalld($last)) {
                        $stop = flow_ordrar_solar_next_stop($last, 'boka_bestall');
                    } else {
                        $stop = 'boka_bestall';
                    }
                } elseif ($action === 'ordrar.boka') {
                    $stop = flow_ordrar_is_solbatteri($last) ? 'bestall' : 'fakturering';
                } elseif ($action === 'ordrar.vad') {
                    $stop = flow_ordrar_wants_advance($_POST) ? 'spec' : 'bekrafta';
                } elseif ($action === 'ordrar.payout_retry') {
                    $stop = 'fakturering';
                } elseif ($action === 'ordrar.fakturering' || $action === 'ordrar.fortnox_uppdatera' || $action === 'ordrar.fortnox_ersatt') {
                    $stop = 'fakturering';
                } elseif ($action === 'ordrar.bestall_steg') {
                    $stop = flow_ordrar_wants_advance($_POST) && flow_ordrar_bestalld($last) ? 'fakturering' : 'bestall';
                } elseif (flow_ordrar_is_solbatteri($last) && flow_ordrar_bestalld($last)) {
                    $stop = flow_ordrar_solar_next_stop($last, 'bestall');
                } else {
                    $stop = 'bestall';
                }
                $payload = array_merge($payload, flow_ordrar_ajax_stop_payload($last, $stop, $flash));
            }
            if (is_array($last) && !empty($last['due_at'])) {
                $payload['due'] = flow_reminder_due_with_clock(flow_format_due($last['due_at']), (string) $last['due_at']);
                $payload['due_contact'] = flow_format_due_contact($last['due_at']);
                $payload['due_value'] = flow_due_input_value($last['due_at']);
                $payload['due_late'] = !$last['completed_at'] && $last['due_at'] < flow_now();
                $payload['today'] = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
            }
            if (is_array($last) && array_key_exists('ringt', $last)) {
                $payload['heading'] = flow_reminder_heading($last);
                $payload['tap_total'] = flow_reminder_tap_total($last);
                $payload['tap_label'] = flow_reminder_tap_total_label($last);
            }
            if ($action === 'reminder.create' && is_array($last)) {
                $payload['reused'] = !empty($last['reused']);
                $payload['flash'] = $flash;
                $createQ = function_exists('flow_reminder_create_query_extra')
                    ? flow_reminder_create_query_extra($last)
                    : array_merge(flow_reminder_saved_query($last), ['flash' => $flash !== '' ? $flash : null]);
                $payload['next'] = flow_reminders_url($createQ);
                $payload['shown'] = !empty($GLOBALS['_FLOW_REMINDER_SHOWN']);
                $closedTid = function_exists('flow_reminder_create_closed_tid') ? flow_reminder_create_closed_tid() : '';
                if ($closedTid !== '') {
                    $payload['closed_thread'] = $closedTid;
                    $payload['reopen'] = flow_url('index.php?p=inkorg');
                }
            }
            if (is_array($last) && in_array($action, ['reminder.create', 'reminder.toggle', 'reminder.snooze', 'reminder.update', 'reminder.due'], true)) {
                $payload['id'] = (int) ($last['id'] ?? 0);
                $payload['html'] = flow_reminder_row($last, $action === 'reminder.toggle' && empty($last['completed_at']));
                $payload['tags'] = flow_parse_tags($last['tags'] ?? []);
                if ($action === 'reminder.create' && isset($GLOBALS['_FLOW_REMINDER_COUNTS']) && is_array($GLOBALS['_FLOW_REMINDER_COUNTS'])) {
                    $payload['counts'] = $GLOBALS['_FLOW_REMINDER_COUNTS'];
                } else {
                    $payload['counts'] = flow_reminder_view_counts($store);
                }
                unset($GLOBALS['_FLOW_REMINDER_COUNTS'], $GLOBALS['_FLOW_REMINDER_SHOWN']);
            }
            if ($action === 'reminder.trash') {
                // Ingen html: bindTrashForm tar bort raden i DOM. Räknarna uppdateras för flikarna.
                $payload['id'] = (int) ($_POST['id'] ?? 0);
                $payload['flash'] = $flash;
                $payload['counts'] = flow_reminder_view_counts($store);
            }
            if ($action === 'reminder.tag' && !empty($GLOBALS['_FLOW_OPEN_ORDRAR'])) {
                $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
                $rid = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
                $company = is_array($purchase)
                    ? (string) ($purchase['company'] ?? flow_selected_company())
                    : flow_selected_company();
                $payload['next'] = flow_ordrar_url([
                    'id' => $rid,
                    'co' => $company,
                    'flash' => $flash !== '' ? $flash : null,
                    'stop' => 'bekrafta',
                ]);
            }
            $vunnenNotice = trim((string) ($GLOBALS['_FLOW_VUNNEN_NOTICE'] ?? ''));
            if ($vunnenNotice !== '') {
                $payload['warn'] = $vunnenNotice;
            }
            flow_json($payload);
        }
        flow_redirect(flow_after_action($page, $action, $flash));
    } catch (Throwable $e) {
        $busy = $e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e));
        if ($busy && function_exists('flow_pdo_busy_response')) {
            flow_pdo_busy_response($e);
        }
        $error = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : ($e->getMessage() !== '' ? $e->getMessage() : 'Något gick fel.');
        $code = function_exists('flow_inkorg_error_status') ? flow_inkorg_error_status($e) : ($e instanceof InvalidArgumentException ? 422 : 500);
        if (!$e instanceof FlowDbBusyException && function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e)) {
            $code = 503;
        }
        http_response_code($code);
        if (!function_exists('flow_log_skip_expected_refusal') || !flow_log_skip_expected_refusal($e)) {
            flow_log_app_error(flow_log_surface_from_action($action), $error, ['level' => function_exists('flow_log_level_for_throwable') ? flow_log_level_for_throwable($e) : '']);
        }
        $publicError = function_exists('flow_public_error_text')
            ? flow_public_error_text($e)
            : (($e instanceof InvalidArgumentException || $e instanceof FlowDbBusyException) ? ($e->getMessage() !== '' ? $e->getMessage() : 'Något gick fel.') : 'Något gick fel.');
        if ($action !== 'ordrar.delete' && str_starts_with($action, 'ordrar.') && function_exists('flow_ordrar_save_fail_text')) {
            $publicError = flow_ordrar_save_fail_text($publicError);
        }
        $publicError = flow_fortnox_reconnect_text($publicError);
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => $publicError] + flow_fortnox_reconnect_payload($publicError), $code);
        }
        $error = $publicError;
    }
}

try {
    flow_render_page($store, $page, $flash, $error);
} catch (Throwable $e) {
    $busy = $e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e));
    if ($busy && function_exists('flow_pdo_busy_response')) {
        flow_pdo_busy_response($e);
    }
    http_response_code($busy ? 503 : 500);
    if (function_exists('flow_log_uncaught')) {
        flow_log_uncaught('app', $e);
    } else {
        flow_log_app_error('app', $e->getMessage());
    }
    $public = function_exists('flow_public_error_text') ? flow_public_error_text($e) : ($busy ? $e->getMessage() : 'Något gick fel.');
    $public = flow_fortnox_reconnect_text($public);
    if (function_exists('flow_wants_json') && flow_wants_json()) {
        flow_json(['ok' => false, 'error' => $public] + flow_fortnox_reconnect_payload($public), $busy ? 503 : 500);
    }
    echo '<!doctype html><meta charset="utf-8"><p>' . htmlspecialchars($public, ENT_QUOTES, 'UTF-8') . '</p>';
}
flow_finish_http_response();

function flow_handle_action(FlowStore $store, string $action): string
{
    if (!flow_ext_post_action_allowed($action)) {
        throw new InvalidArgumentException('Okänd åtgärd.'); // kundunik POST-action (fullmaktsautomatik) som kunden inte har
    }
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited() && $action !== 'offert.defaults') {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (function_exists('flow_orders_api_enter')) {
        flow_orders_api_enter($action);
    }
    if (str_starts_with($action, 'reminder.') && !isset($GLOBALS['_FLOW_LM_FOREGROUND_MAX'])) {
        $GLOBALS['_FLOW_LM_FOREGROUND_MAX'] = 2; // åtgärder i påminnelser (t.ex. klar med close_lead): högst 2 Lantmäteri-uppslag, resten köas
    }
    switch ($action) {
        case 'reminder.create':
            return flow_reminders_api_create($store, $_POST);

        case 'reminder.toggle':
            // done=1/0 från bocken sätter läget uttryckligen (ingen dubbelvändning).
            $want = array_key_exists('done', $_POST) ? ((string) $_POST['done'] === '1') : null;
            $row = flow_reminders_api_complete($store, (int) ($_POST['id'] ?? 0), $want);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return !empty($row['completed_at']) ? 'Klar.' : 'Öppen igen.';

        case 'reminder.due':
            $dueId = (int) ($_POST['id'] ?? 0);
            $dueExisting = $dueId > 0 ? flow_get_reminder($store, $dueId) : null;
            // H-REM-1: Ångra efter knuff skickar bara due_at. completed_at i
            // posten är ögonblicksbilden från före knuffen och får inte öppna
            // ett kort som markerats Klar efteråt. saveReminder läser om raden
            // i transaktionen, så Klar som landar samtidigt ligger kvar.
            $fields = flow_reminder_due_fields($_POST, is_array($dueExisting) ? $dueExisting : null);
            $row = flow_reminders_api_due($store, $dueId, $fields);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Tid sparad.';

        case 'reminder.update':
            return flow_reminders_api_update($store, $_POST);

        case 'reminder.tap':
            return flow_reminders_api_tap($store, (int) ($_POST['id'] ?? 0), (string) ($_POST['field'] ?? ''));


        case 'reminder.flag':
            $row = flow_reminders_api_toggle_flag($store, (int) ($_POST['id'] ?? 0));
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return !empty($row['flagged']) ? 'Flaggad.' : 'Avflaggad.';

        case 'reminder.tag':
            // Sidan släpper bara den exakta flaggan. Domänen tar bort ordern.
            if ((string) ($_POST['drop_related'] ?? '') === '1') {
                $_POST['drop_related'] = '1';
            } else {
                unset($_POST['drop_related']);
            }
            return flow_reminders_api_tag($store, $_POST);

        case 'reminder.snooze':
            return flow_reminders_api_snooze($store, (int) ($_POST['id'] ?? 0), (string) ($_POST['by'] ?? ''));

        case 'reminder.who':
            $row = flow_reminders_api_set_owner($store, $_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'reminder.restore':
            // Samma behörighet som reminder.trash (bolagskontroll i flow_reminder_restore). Tar bort deleted_at/deleted_by.
            $GLOBALS['_FLOW_LAST_ROW'] = flow_reminders_api_restore($store, (int) ($_POST['id'] ?? 0));
            return 'Återställd.';

        case 'reminder.trash':
            // Mjuk radering (deleted_at), aldrig hård. Utan confirm kastas «Bekräfta raderingen.».
            $GLOBALS['_FLOW_LAST_ROW'] = flow_reminders_api_trash($store, (int) ($_POST['id'] ?? 0), (string) ($_POST['confirm'] ?? '') === '1');
            return 'Raderad.';

        case 'purchase.start':
            $row = flow_purchase_start($store, (int) ($_POST['id'] ?? 0), (string) ($_POST['kind'] ?? ''));
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            return '';

        case 'purchase.save':
            $row = flow_purchase_save($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            return !empty($row['done']) ? 'Sparad.' : '';

        case 'ordrar.staff_owner':
            $row = flow_ordrar_set_staff_owner((int) ($_POST['id'] ?? 0), (string) ($_POST['staff'] ?? $_POST['owner'] ?? ''));
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            return 'Tillhör sparad.';

        case 'ordrar.confirm':
        case 'ordrar.spara':
            $row = flow_ordrar_save_questions($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.nasta':
            $row = flow_ordrar_save_questions($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.slutfor':
            $row = flow_ordrar_slutfor($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_slutfor_flash($row, $store);

        case 'ordrar.fortnox_utan_bokning':
            $before = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $hadOrder = trim((string) ($before['fortnox_order'] ?? '')) !== '';
            $row = flow_ordrar_fortnox_utan_bokning($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
            if ($hadOrder && $orderNo !== '') {
                return 'Fortnox-order ' . $orderNo . ' finns redan.';
            }
            if ($orderNo !== '') {
                return 'Fortnox-order ' . $orderNo . ' skapad.';
            }
            return 'Fortnox-order skapades inte.';

        case 'ordrar.pick':
            $row = flow_ordrar_save_pick($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return '';

        case 'ordrar.laddbox':
            $row = flow_ordrar_save_laddbox($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.batterisol':
            $row = flow_ordrar_save_batterisol($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (flow_ordrar_wants_advance($_POST) && flow_ordrar_is_solbatteri($row) && flow_ordrar_foranmalan_status($row) === 'A') {
                $steps = is_array($row['steps'] ?? null) ? $row['steps'] : [];
                if (trim((string) ($row['fullmakt_start_at'] ?? '')) !== '' && trim((string) ($steps['foranmald'] ?? '')) === '') {
                    return 'E-signering startad.';
                }
                if ((trim((string) ($row['seom_sam_sent_at'] ?? '')) !== '' || trim((string) ($row['seom_blankett_at'] ?? '')) !== '') && trim((string) ($steps['foranmald'] ?? '')) === '') {
                    return 'SEOM-blankett skapad. Den mejlas inte automatiskt.';
                }
                if (trim((string) ($steps['foranmald'] ?? '')) !== '') {
                    return 'Föranmälan skickad.';
                }
            }
            $fortnoxNote = trim((string) ($row['fortnox_error'] ?? ''));
            return $fortnoxNote !== '' ? 'Sparad. ' . $fortnoxNote : 'Sparad.';

        case 'ordrar.foranmalan':
            $row = flow_ordrar_save_foranmalan($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_is_utkast_post($_POST) ? 'Sparad.' : 'Föranmälan skickad.';

        case 'ordrar.foranmalan_resend':
            $row = flow_ordrar_foranmalan_resend($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Föranmälan skickad igen.';

        case 'ordrar.plombbrytning':
            $row = flow_ordrar_plombbrytning_save($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $deliver = (string) ($row['_plomb_deliver'] ?? '');
            if ($deliver === 'sent') {
                return 'Plombbrytning skickad till AgentApi.';
            }
            if ($deliver === 'kept') {
                return 'Plombbrytning är redan skickad till AgentApi.';
            }
            return 'Sparad.';

        case 'ordrar.foranmalan-status':
            $row = flow_ordrar_save_foranmalan_status($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.foranmalan_status_live':
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            if (!function_exists('flow_agent_api_ordrar_status_read')) {
                throw new InvalidArgumentException('Kunde inte läsa status från AgentApi.');
            }
            $read = flow_agent_api_ordrar_status_read($row);
            if (($read['ok'] ?? false) !== true) {
                throw new InvalidArgumentException('Kunde inte läsa status från AgentApi.');
            }
            $fresh = function_exists('flow_purchase_get') ? flow_purchase_get((int) ($row['reminder_id'] ?? 0)) : null;
            $row = is_array($fresh) ? $fresh : $row;
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Status uppdaterad.';

        case 'ordrar.faktura_makulera':
            $row = flow_ordrar_faktura_makulera($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fakturan är makulerad.';

        case 'ordrar.faktura_kreditera':
            $row = flow_ordrar_faktura_kreditera($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fakturan är krediterad.';

        case 'ordrar.orderrader':
            $row = flow_ordrar_save_orderrader($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.install_note':
            $row = flow_ordrar_save_install_note($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.solkoll':
            if (!flow_ext_module_active('solkoll.php') || !function_exists('flow_solkoll_run_order')) {
                throw new InvalidArgumentException('Okänd åtgärd.'); // Solkoll är kundkod (kroken modules)
            }
            $row = flow_solkoll_run_order((int) ($_POST['id'] ?? 0));
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return trim((string) ($row['solkoll_note'] ?? '')) !== '' ? (string) $row['solkoll_note'] : 'Solkoll klart.';

        case 'ordrar.vad':
            $row = flow_ordrar_save_vad($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.fakturering':
            try {
                flow_ordrar_fakturering_gate($_POST);
            } catch (InvalidArgumentException $e) {
                $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                throw $e;
            }
            $row = flow_ordrar_save_fakturering($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $created = flow_ordrar_fakturering_intent($_POST) === 'faktura';
            if ($created && flow_ordrar_payout_any_failed($row)) {
                $detail = flow_ordrar_payout_failed_errors($row);
                return 'Faktura skapad. Kreditering misslyckades för minst en utbetalning.' . ($detail !== '' ? ' ' . $detail : '');
            }
            if ($created) {
                return 'Faktura skapad.';
            }
            $changes = trim((string) ($GLOBALS['_FLOW_FAKTURA_CHANGES'] ?? ''));
            unset($GLOBALS['_FLOW_FAKTURA_CHANGES']);
            return $changes !== '' ? 'Sparad. ' . $changes : 'Sparad.';

        case 'ordrar.payout_retry':
            $row = flow_ordrar_payout_retry($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_payout_retry_flash($row, trim((string) ($_POST['payout_id'] ?? '')));

        case 'ordrar.bestall_steg':
            $row = flow_ordrar_save_bestall_steg($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_bestalld($row) && flow_ordrar_wants_advance($_POST) ? 'Beställd.' : 'Sparad.';

        case 'ordrar.boka_bestall':
            $row = flow_ordrar_save_boka_bestall($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $status = flow_ordrar_bestallning_status($row);
            if ($status === 'B') {
                return 'Sparad.';
            }
            if (flow_ordrar_wants_advance($_POST) && flow_ordrar_is_booked($row) && flow_ordrar_bestalld($row)) {
                return $status === 'A' ? 'Beställd.' : 'Sparad.';
            }
            return 'Sparad.';

        case 'ordrar.bestall':
            $row = flow_ordrar_save_bestall($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_is_utkast_post($_POST) ? 'Sparad.' : 'Beställd.';

        case 'ordrar.stang':
            $row = flow_ordrar_stang($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (array_key_exists('done', $_POST) && (string) $_POST['done'] === '0') {
                return 'Öppen igen.';
            }
            return 'Stängt.';

        case 'ordrar.anteckning_spara':
            $saved = flow_onote_save($_POST, $_FILES);
            $GLOBALS['_FLOW_ONOTE_CARD'] = flow_onote_card_for_order((int) $saved['order_id']);
            return 'Anteckningen är sparad.';

        case 'ordrar.anteckning_radera':
            $noteOrder = flow_onote_delete($_POST);
            $GLOBALS['_FLOW_ONOTE_CARD'] = flow_onote_card_for_order($noteOrder);
            return 'Anteckningen är borttagen.';

        case 'ordrar.manual_done':
            $row = flow_ordrar_manual_done($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_ordrar_manual_done_on($row) ? 'Ordern är klarmarkerad.' : 'Klarmarkeringen är ångrad.';

        case 'ordrar.objekt':
            $row = flow_ordrar_save_objekt($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.delete':
            $row = flow_ordrar_delete($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Raderad.';

        case 'ordrar.restore':
            $row = flow_ordrar_restore($_POST, $store);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Radering ångrad.';

        case 'ordrar.seom_customer_send':
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $row = flow_seom_fullmakt_send_customer($row);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'SEOM-blankett skickad till kunden.';

        case 'ordrar.seom_esign_create':
        case 'ordrar.seom_esign_send':
        case 'ordrar.seom_esign_test':
        case 'ordrar.seom_esign_test_send':
        case 'ordrar.seom_esign_test_discard':
            flow_ext_require('seom_esign.php');
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            if ($action === 'ordrar.seom_esign_create') {
                $row = flow_seom_esign_create($row);
                $seomEsignFlash = 'Signeringslänk skapad. Inget har skickats.';
            } elseif ($action === 'ordrar.seom_esign_test') {
                $row = flow_seom_esign_create($row, true);
                $seomEsignFlash = 'Testsignering skapad med påhittade uppgifter. Inget har skickats.';
            } elseif ($action === 'ordrar.seom_esign_test_send') {
                $row = flow_seom_esign_test_send($row);
                $seomEsignFlash = 'Testutskicket är skickat till testmottagaren.';
            } elseif ($action === 'ordrar.seom_esign_test_discard') {
                $row = flow_seom_esign_test_discard($row);
                $seomEsignFlash = 'Testsigneringen är borttagen.';
            } else {
                $row = flow_seom_esign_send($row);
                $seomEsignFlash = 'Signeringen är skickad till kunden.';
            }
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return $seomEsignFlash;

        case 'ordrar.branch_alp_send':
            flow_ext_require('branch_alp.php');
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $row = flow_branch_alp_send($row);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $alpErr = trim((string) ($row['branch_alp_error'] ?? ''));
            return $alpErr !== '' ? $alpErr : 'ALP-blankett skickad till kunden.';

        case 'ordrar.branch_alp_mail_resend':
            flow_ext_require('branch_alp.php');
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $row = flow_branch_alp_mail_resend($row);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $mailErr = trim((string) ($row['branch_alp_signed_mail_error'] ?? ''));
            return $mailErr !== '' ? $mailErr : 'Den signerade ALP:en är mejlad till bolaget.';

        case 'ordrar.fullmakt_ny':
            $row = flow_ellevio_fullmakt_new_from_input($_POST, $store);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (!empty($row['fullmakt_new_kept'])) {
                return 'En ny e-signering skickades nyss. Inget mer skickades.';
            }
            if (trim((string) ($row['fullmakt_start_at'] ?? '')) !== '' && trim((string) ($row['fullmakt_error'] ?? '')) === '') {
                return 'Ny e-signering startad. Den gamla länken ligger kvar.';
            }
            $newError = trim((string) ($row['fullmakt_error'] ?? ''));
            return $newError !== '' ? $newError : 'Ny e-signering kunde inte startas.';

        case 'ordrar.fullmakt_resend':
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $row = flow_ellevio_fullmakt_resend($row, $store);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (trim((string) ($row['fullmakt_start_at'] ?? '')) !== '' && trim((string) ($row['fullmakt_error'] ?? '')) === '') {
                return 'E-signering startad.';
            }
            if (flow_ellevio_fullmakt_was_mailed($row)) {
                $mailPath = function_exists('flow_system_mail_path_label')
                    ? flow_system_mail_path_label(trim((string) ($row['fullmakt_mail_path'] ?? '')))
                    : '';
                return $mailPath !== '' ? 'E-signering skickad via ' . $mailPath . '.' : 'E-signering skickad.';
            }
            $mailError = trim((string) ($row['fullmakt_error'] ?? ''));
            return $mailError !== '' ? $mailError : 'Mejlet kunde inte skickas.';

        case 'ordrar.advance':
            $row = flow_ordrar_require((int) ($_POST['id'] ?? 0));
            $from = trim((string) ($_POST['from'] ?? ''));
            if ($from === 'eon') {
                $row = flow_ordrar_foranmalan_nasta($store, $row);
            } elseif ($from === 'fardiganmal' || $from === 'fakturera') {
                $row = flow_ordrar_stamp_today($row, 'fardiganmald');
                $row['updated_at'] = flow_now();
                $row = flow_purchase_put($row);
            }
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if ($from === 'eon') {
                if (flow_ordrar_foranmalan_alp($row)) {
                    return 'Sparad. ALP-blanketten skickas till kunden med knappen i föranmälan.';
                }
                if (function_exists('flow_ellevio_fullmakt_applies') && flow_ellevio_fullmakt_applies($row)) {
                    return 'E-signering startad.';
                }
                if (function_exists('flow_seom_fullmakt_applies') && flow_seom_fullmakt_applies($row)) {
                    $seomStatus = flow_ordrar_foranmalan_status($row);
                    if ($seomStatus === 'B' || $seomStatus === 'C') {
                        return 'Sparad.';
                    }
                    return 'SEOM-blankett skapad. Den mejlas inte automatiskt.';
                }
                return 'Föranmälan skickad.';
            }
            return '';

        case 'ordrar.boka':
            $row = flow_ordrar_create_booking($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_booking_saved_flash('Bokad.');

        case 'ordrar.fortnox_invoice_owners':
            $res = flow_ordrar_fortnox_invoice_owners($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $res;
            return !empty($res['applied']) ? 'Fakturan uppdaterad.' : 'Kontrollerad.';

        case 'ordrar.fortnox_retry':
            $row = flow_ordrar_fortnox_retry($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fortnox-order skapad.';

        case 'ordrar.fortnox_uppdatera':
            $res = flow_ordrar_fortnox_uppdatera($_POST);
            if (is_array($res['row'] ?? null)) {
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $res['row'];
                $GLOBALS['_FLOW_LAST_ROW'] = $res['row'];
            }
            if (empty($res['ok'])) {
                throw new InvalidArgumentException((string) ($res['message'] ?? 'Fortnox-ordern kunde inte uppdateras.'));
            }
            return (string) $res['message'];

        case 'ordrar.fortnox_ersatt':
            $res = flow_ordrar_fortnox_ersatt($_POST);
            if (is_array($res['row'] ?? null)) {
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $res['row'];
                $GLOBALS['_FLOW_LAST_ROW'] = $res['row'];
            }
            if (empty($res['ok'])) {
                throw new InvalidArgumentException((string) ($res['message'] ?? 'Fortnox-ordern kunde inte ersättas.'));
            }
            return (string) $res['message'];

        case 'ordrar.fortnox':
            $row = flow_ordrar_create_fortnox($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fortnox-order skapad.';

        case 'deal.create':
        case 'deal.update':
        case 'deal.step':
        case 'deal.note':
        case 'deal.delete':
        case 'deal.link':
        case 'deal.unlink':
        case 'deal.next_step':
            require_once __DIR__ . '/src/deals.php';
            return flow_deals_http_action($action);

        case 'case.create':
        case 'case.update':
        case 'case.status':
        case 'case.take':
        case 'case.note':
        case 'case.priority':
        case 'case.macro':
        case 'case.macro_save':
        case 'case.macro_delete':
        case 'case.delete':
        case 'case.create_from_inbox':
            require_once __DIR__ . '/src/cases.php';
            return flow_cases_http_action($action);

        case 'booking.create':
        case 'booking.update':
        case 'booking.move':
        case 'booking.buffer':
        case 'booking.external':
        case 'booking.contact_by_email':
        case 'booking.cancel':
        case 'calendar_log.cleanup':
        case 'booking.delete_silent':
        case 'booking.remind':
            return flow_booking_http_action($store, $action);


        case 'settings.webhook':
            if (!function_exists('flow_may_edit_webhook') || !flow_may_edit_webhook()) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            flow_save_outgoing_webhook($store, (string) ($_POST['outgoing_webhook_url'] ?? ''));
            return 'Zapier sparad.';

        case 'settings.incoming_token':
            flow_rotate_incoming_token($store);
            return 'Ny token sparad.';

        case 'offert.defaults':
            flow_offert_save_standard($store, $_POST);
            return 'Sparad.';

        case 'outlook.connect':
        case 'outlook.disconnect':
            throw new InvalidArgumentException('Kalendrarna läses direkt från Microsoft 365.');

        case 'inkop.list':
            require_once __DIR__ . '/src/inkop/InkopApi.php';
            $GLOBALS['_FLOW_LAST_ROW'] = ['mallar' => flow_inkop_api_list()];
            return '';

        case 'inkop.save':
            require_once __DIR__ . '/src/inkop/InkopApi.php';
            $saved = flow_inkop_api_save($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = ['mall' => $saved, 'mallar' => flow_inkop_api_list()];
            return 'Mall sparad.';

        case 'inkop.company':
            require_once __DIR__ . '/src/inkop/InkopApi.php';
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkop_api_company((string) ($_POST['company'] ?? ''));
            return '';

        case 'bugg.submit':
            return flow_bug_submit($_POST, $_FILES);

        case 'sack.send':
            if (!flow_ext_catalog_has('sack')) {
                throw new InvalidArgumentException('Okänd åtgärd.');
            }
            $result = flow_sack_send($_POST);
            if (empty($result['ok'])) {
                throw new RuntimeException((string) ($result['error'] ?? 'Kunde inte skicka mejlet.'));
            }
            $GLOBALS['_FLOW_LAST_ROW'] = $result;
            return 'Hämtning skickad.';

        case 'inkorg.send_quote':
            $sent = flow_inbox_http_action($action);
            if (str_starts_with($sent, 'Offerten skickad.')) {
                $tid = trim((string) ($_POST['thread'] ?? ''));
                $rem = ($tid !== '' && function_exists('flow_lead_find_reminder')) ? flow_lead_find_reminder($tid, '') : null;
                $rid = is_array($rem) ? (int) ($rem['id'] ?? 0) : 0;
                if ($rid > 0) {
                    $GLOBALS['_FLOW_QUOTE_REMINDER'] = $rid;
                }
            }
            return $sent;

        case 'inkorg.relabel':
        case 'inkorg.handled':
        case 'inkorg.rule_save':
        case 'inkorg.sender_rules_import':
        case 'inkorg.rule_toggle':
        case 'inkorg.list_save':
        case 'inkorg.thread':
        case 'inkorg.read':
        case 'inkorg.assign':
        case 'inkorg.set_subject':
        case 'inkorg.contact_person':
        case 'inkorg.reply':
        case 'inkorg.pamin_change':
        case 'inkorg.pamin_delete':
        case 'inkorg.case_new':
        case 'inkorg.approve':
        case 'inkorg.draft_delete':
        case 'inkorg.draft_undo':
        case 'inkorg.tag_save':
        case 'inkorg.tag_delete':
        case 'inkorg.view_save':
        case 'inkorg.view_delete':
        case 'inkorg.svar_save':
        case 'inkorg.svar_delete':
        case 'inkorg.list_delete':
        case 'inkorg.rule_delete':
        case 'inkorg.rule_move':
        case 'inkorg.token':
        case 'inkorg.clear_source':
        case 'inkorg.stats':
        case 'inkorg.graph_cutover':
        case 'inkorg.dedup_scan':
        case 'inkorg.fortnox_kundlista':
        case 'inkorg.merge_duplicate':
        case 'inkorg.link_customer':
        case 'inkorg.merge_candidates':
        case 'inkorg.merge':
        case 'inkorg.forward':
        case 'inkorg.graph_status':
        case 'inkorg.graph_catchup':
        case 'inkorg.reclassify':
        case 'inkorg.llm_key':
        case 'inkorg.trash':
        case 'inkorg.restore':
        case 'inkorg.junk':
        case 'inkorg.not_junk':
        case 'inkorg.rule_test':
        case 'inkorg.flag':
        case 'inkorg.learn_undo':
        case 'inkorg.settings_save':
        case 'inkorg.rebook_save':
        case 'inkorg.auto_save':
        case 'inkorg.rebook_run':
        case 'inkorg.example_delete':
        case 'inkorg.rules_grok_only':
        case 'inkorg.contact_save':
        case 'inkorg.contact_delete':
        case 'inkorg.contact_restore':
        case 'inkorg.unlinked_logins':
        case 'inkorg.contacts_backfill':
            return flow_inbox_http_action($action);

        case 'kontakter.paste':
            if (!function_exists('flow_kontakt_paste_preview')) {
                require_once __DIR__ . '/src/kontakt_paste.php';
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_kontakt_paste_preview((string) ($_POST['blob'] ?? ''));
            return '';

        case 'kontakter.checked':
            if (!function_exists('flow_kontakt_checked_save')) {
                require_once __DIR__ . '/src/kontakt_paste.php';
            }
            $row = flow_kontakt_checked_save($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (($row['saved'] ?? true) === false && is_array($row['dubblett'] ?? null)) {
                // Utan JS finns ingen «Spara ändå»-knapp: säg att inget sparades och var kontakten finns (#1346).
                return 'Inget sparat. Det finns redan en kontakt med samma e-post. Uppgifterna hämtas från den kontakten och ändringar sparas på den. Öppna den, eller spara ändå som egen kontakt.';
            }
            return 'Sparad.';

        case 'kontakter.save':
            require_once __DIR__ . '/src/contacts/ContactsApi.php';
            $row = flow_contacts_api_save($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = flow_kontakt_public($row);
            return 'Sparad.';

        case 'kontakter.anteckning':
            require_once __DIR__ . '/src/contacts/ContactsApi.php';
            $GLOBALS['_FLOW_LAST_ROW'] = flow_contacts_api_note_add($_POST);
            return 'Anteckningen sparad.';

        case 'kontakter.csv_upload': // CSV-import steg 1: fil ur $_FILES, tenant och användare ur sessionen
        case 'kontakter.csv_preview':
        case 'kontakter.csv_import':
        case 'kontakter.csv_export':
        case 'kontakter.csv_clear':
            require_once __DIR__ . '/src/kontakter/csv_import.php';
            require_once __DIR__ . '/src/kontakter/csv_export.php';
            if ($action === 'kontakter.csv_export') {
                flow_kontakter_csv_export($store, $_POST); // strömmar och avslutar
            }
            if ($action === 'kontakter.csv_clear') {
                flow_kontakter_csv_clear();
                return 'Filen togs bort.';
            }
            if ($action === 'kontakter.csv_import') {
                $csv = flow_kontakter_csv_import($_POST);
                $GLOBALS['_FLOW_LAST_ROW'] = $csv;
                return flow_kontakter_csv_flash($csv);
            }
            $csv = $action === 'kontakter.csv_upload'
                ? flow_kontakter_csv_upload(is_array($_FILES['csv'] ?? null) ? $_FILES['csv'] : [])
                : flow_kontakter_csv_preview($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $csv;
            return empty($csv['ok']) ? (string) $csv['error'] : 'Filen är läst.';

        case 'kontakter.fortnox_kund':
            // Kontakten laddas ur lagret (tenant och bolagsfilter); inget kund- eller tenantfält läses ur POST. Samma grind som kontakter.save.
            require_once __DIR__ . '/src/fortnox_kund_generell.php';
            $id = trim((string) ($_POST['id'] ?? ''));
            $text = flow_fortnox_contact_sync($id);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $id];
            return $text;

        case 'kontakter.fortnox_order':
            // Samma grind som kontakter.fortnox_kund; kontakten laddas ur lagret, ingen kund eller tenant ur POST.
            require_once __DIR__ . '/src/fortnox_kund_generell.php';
            $id = trim((string) ($_POST['id'] ?? ''));
            $text = flow_fortnox_contact_order($id);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $id];
            return $text;

        case 'kontakter.spiris_kund':
            // Som kontakter.fortnox_kund: kontakten laddas ur lagret, ingen kund eller tenant ur POST. Vilande/ej ansluten ⇒ «Inte tillgänglig.»
            require_once __DIR__ . '/src/spiris_kund_generell.php';
            $id = trim((string) ($_POST['id'] ?? ''));
            $text = flow_spiris_contact_sync($id);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $id];
            return $text;

        case 'kontakter.spiris_faktura':
            // Som kontakter.spiris_kund: kontakten laddas ur lagret, ingen kund eller tenant ur POST.
            require_once __DIR__ . '/src/spiris_kund_generell.php';
            $id = trim((string) ($_POST['id'] ?? ''));
            $text = flow_spiris_contact_invoice($id);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $id];
            return $text;

        case 'kontakter.dedupe_avfarda':
            // IKK C3 (kärnkund): avfärda ett dubblettförslag. CSRF-grinden ligger före; tenant ur sessionen, fingeravtryck räknas ur kontakterna.
            require_once __DIR__ . '/src/kontakter_ikk_dubblett.php';
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => ''];
            return flow_ikk_dedupe_dismiss($_POST);

        case 'kontakter.delete':
            require_once __DIR__ . '/src/contacts/ContactsApi.php';
            flow_contacts_api_delete((string) ($_POST['id'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => ''];
            return 'Raderad.';

        case 'kontakter.restore':
            require_once __DIR__ . '/src/contacts/ContactsApi.php';
            flow_contacts_api_restore((string) ($_POST['id'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => ''];
            return 'Återställd.';

        case 'kontakter.pnr':
            require_once __DIR__ . '/src/contacts/ContactsApi.php';
            $pnr = flow_contacts_api_reveal_pnr((string) ($_POST['id'] ?? ''), (string) ($_POST['slot'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = [
                'id' => trim((string) ($_POST['id'] ?? '')),
                'personnummer' => $pnr,
            ];
            return '';

        case 'crm.set_relation':
            // CRM (kund ≠ 1): manuell relation på kontakten. CSRF-grinden ligger före flow_handle_action; tenant ur sessionen, aldrig ur POST.
            require_once __DIR__ . '/src/crm/CrmApi.php';
            return crm_api_set_relation($_POST);

        case 'notes.create':
        case 'notes.update':
        case 'notes.delete':
        case 'notes.photo':
        case 'notes.photo_delete':
        case 'notes.restore':
        case 'notes.meta':
        case 'notes.version_restore':
        case 'notes.section_save':
        case 'notes.section_archive':
        case 'notes.link':
        case 'notes.mention':
        case 'notes.task':
            require_once __DIR__ . '/src/notes/NotesApi.php';

            return flow_notes_http_action($action);

        case 'notiser.save':
        case 'notiser.restore':
        case 'notiser.restore_pdf':
        case 'notiser.toggle':
            require_once __DIR__ . '/src/notiser/NotisApi.php';

            return flow_notiser_http_action($action);

        case 'nyhetsbrev.create':
        case 'nyhetsbrev.save':
        case 'nyhetsbrev.block':
        case 'nyhetsbrev.design_save':
        case 'nyhetsbrev.to_visual':
        case 'nyhetsbrev.template_save':
        case 'nyhetsbrev.template_use':
        case 'nyhetsbrev.template_archive':
        case 'nyhetsbrev.delete':
        case 'nyhetsbrev.send':
            require_once __DIR__ . '/src/nyhetsbrev.php';

            return flow_nyhetsbrev_action($action, $_POST);

        case 'utskick.test':
        case 'utskick.confirm':
        case 'utskick.pause':
        case 'utskick.cancel':
        case 'utskick.resume':
        case 'utskick.copy':
        case 'utskick.resend':
        case 'utskick.followup':
        case 'utskick.segment_save':
        case 'utskick.segment_archive':
        case 'utskick.segment_use':
        case 'utskick.gate_on':
        case 'utskick.gate_off':
        case 'utskick.cap':
        case 'utskick.suppress':
        case 'utskick.suppress_import':
        case 'utskick.unsuppress':
        case 'utskick.unsub_preview':
        case 'utskick.pref_preview':
        case 'utskick.pref_import':
        case 'utskick.pref_remove':
        case 'utskick.dns':
        case 'utskick.export':
        case 'utskick.provider':
            require_once __DIR__ . '/src/utskick_actions.php';

            return flow_utskick_action($action, $_POST);

        case 'calendar.match_debug':
            if (!flow_calendar_match_debug_allowed()) {
                flow_json(['ok' => false, 'error' => 'Inte behörig.'], 403);
            }
            flow_json(flow_calendar_match_debug(
                $store,
                (string) ($_POST['date'] ?? ''),
                (string) ($_POST['who'] ?? '')
            ));

        case 'order.find':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_find')
                ? flow_order_find($_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_refresh':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_refresh')
                ? flow_order_fastighet_refresh($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_undo':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_undo')
                ? flow_order_fastighet_undo($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_suggest':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_suggest')
                ? flow_order_fastighet_suggest($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_preview':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_preview')
                ? flow_order_fastighet_preview($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_enqueue':
            // Snabbt val i dialogen: köar uppslaget (ingen Lantmäteriet-förfrågan här), «Hämtas…» på ordern.
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_lm_queue_enqueue_pick')
                ? flow_lm_queue_enqueue_pick($_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_kick':
            // Sidan visar «Hämtas…»: kör den köade raden för ordern nu i stället för att vänta på cron.
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_lm_queue_kick')
                ? flow_lm_queue_kick($store, (int) ($_POST['order_id'] ?? 0))
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_manual':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_manual')
                ? flow_order_fastighet_manual($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'order.fastighet_save':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_save')
                ? flow_order_fastighet_save($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'ordrar.natbolag_forslag':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_netowner_suggest_run')
                ? flow_netowner_suggest_run($_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'ordrar.owner_pick_align':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_owner_pick_align_run')
                ? flow_owner_pick_align_run($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'ordrar.owner_delete':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_owner_delete_session')
                ? flow_owner_delete_session($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';
        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
}

function flow_after_action(string $page, string $action, string $flash): string
{
    $q = ['flash' => $flash];
    if (in_array($page, ['oversikt', 'attgora'], true) && str_starts_with($action, 'reminder.') && function_exists('flow_dashboard_att_gora_on') && flow_dashboard_att_gora_on()) {
        return flow_url('index.php?' . http_build_query(['p' => 'attgora'] + flow_dashboard_att_gora_vy() + ['flash' => $flash !== '' ? $flash : null])); // Att göra: tillbaka till sidan (bara kärnkunder; gamla formulär till p=oversikt landar också här)
    }
    if (str_starts_with($action, 'case.')) {
        require_once __DIR__ . '/src/cases.php';

        return flow_cases_after_url($flash);
    }
    if (str_starts_with($action, 'deal.')) {
        require_once __DIR__ . '/src/deals.php';

        return flow_deals_after_url($flash);
    }
    if (str_starts_with($action, 'inkorg.')) {
        $url = flow_inkorg_after_action($action, $flash);

        return flow_quote_sent_with_reminder($url, $action, $flash, (int) ($GLOBALS['_FLOW_QUOTE_REMINDER'] ?? 0));
    }
    if (str_starts_with($action, 'nyhetsbrev.')) {
        require_once __DIR__ . '/src/nyhetsbrev.php';

        return flow_nyhetsbrev_redirect($action, $flash);
    }
    if (str_starts_with($action, 'utskick.')) {
        require_once __DIR__ . '/src/utskick_actions.php';

        return flow_utskick_redirect($action, $flash);
    }
    if (str_starts_with($action, 'notiser.')) {
        require_once __DIR__ . '/src/notiser.php';

        return flow_notiser_post_redirect($_POST, $flash);
    }
    if ($action === 'purchase.start' || str_starts_with($action, 'ordrar.')) {
        $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
        $id = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
        $company = is_array($purchase)
            ? (string) ($purchase['company'] ?? flow_selected_company())
            : flow_selected_company();
        $kind = is_array($purchase) ? flow_ordrar_ui_kind($purchase['kind'] ?? '') : '';
        $solar = is_array($purchase) && flow_ordrar_is_solbatteri($purchase);
        $stop = '';
        if ($action === 'ordrar.delete' || $action === 'ordrar.stang') {
            return flow_ordrar_url([
                'co' => $company,
                'flash' => $flash !== '' ? $flash : null,
            ]);
        }
        if ($action === 'ordrar.pick' || $action === 'ordrar.spara' || $action === 'ordrar.confirm' || $action === 'ordrar.install_note') {
            $stop = 'bekrafta';
        } elseif ($action === 'ordrar.nasta') {
            $stop = $solar ? 'spec' : 'bekrafta';
        } elseif ($action === 'ordrar.slutfor' || $action === 'ordrar.fortnox_utan_bokning') {
            $bookedOrOrder = is_array($purchase) && (
                flow_ordrar_is_booked($purchase)
                || flow_ordrar_fakturering_done($purchase)
                || trim((string) ($purchase['fortnox_order'] ?? '')) !== ''
            );
            $stop = $bookedOrOrder ? 'fakturering' : 'bekrafta';
        } elseif ($action === 'ordrar.vad') {
            $stop = flow_ordrar_wants_advance($_POST) ? 'spec' : 'bekrafta';
        } elseif ($action === 'ordrar.batterisol') {
            $stop = flow_ordrar_wants_advance($_POST) ? 'orderrader' : 'spec';
        } elseif ($action === 'ordrar.foranmalan') {
            $stop = flow_ordrar_is_utkast_post($_POST) ? 'eon' : 'fakturering';
        } elseif ($action === 'ordrar.foranmalan-status' || $action === 'ordrar.foranmalan_status_live' || $action === 'ordrar.foranmalan_resend' || $action === 'ordrar.plombbrytning') {
            $stop = 'eon';
        } elseif ($action === 'ordrar.faktura_makulera' || $action === 'ordrar.faktura_kreditera') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.orderrader') {
            $stop = flow_ordrar_wants_advance($_POST) ? 'bestall' : 'orderrader';
        } elseif ($action === 'ordrar.solkoll') {
            $stop = 'orderrader';
        } elseif ($action === 'ordrar.payout_retry') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.fakturering' || $action === 'ordrar.fortnox_uppdatera' || $action === 'ordrar.fortnox_ersatt') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.bestall_steg') {
            $stop = (is_array($purchase) && flow_ordrar_wants_advance($_POST) && flow_ordrar_bestalld($purchase)) ? 'fakturering' : 'bestall';
        } elseif ($action === 'ordrar.boka_bestall') {
            if (!$solar || !is_array($purchase) || !flow_ordrar_wants_advance($_POST) || !flow_ordrar_is_booked($purchase) || !flow_ordrar_bestalld($purchase)) {
                $stop = 'boka_bestall';
            } else {
                $stop = flow_ordrar_solar_next_stop($purchase, 'boka_bestall');
            }
        } elseif ($action === 'ordrar.bestall') {
            if (!$solar || !is_array($purchase) || !flow_ordrar_bestalld($purchase)) {
                $stop = 'bestall';
            } else {
                $stop = flow_ordrar_solar_next_stop($purchase, 'bestall');
            }
        } elseif ($action === 'ordrar.seom_customer_send' || str_starts_with($action, 'ordrar.seom_esign_') || $action === 'ordrar.branch_alp_send' || $action === 'ordrar.branch_alp_mail_resend') {
            $stop = 'eon';
        } elseif ($action === 'ordrar.fullmakt_resend' || $action === 'ordrar.fullmakt_ny') {
            $from = trim((string) ($_POST['from'] ?? ''));
            $stop = ($from === 'boka_bestall' || $from === 'eon') ? $from : 'eon';
        } elseif ($action === 'ordrar.advance') {
            $from = trim((string) ($_POST['from'] ?? ''));
            $stop = is_array($purchase) ? flow_ordrar_solar_next_stop($purchase, $from !== '' ? $from : '') : '';
        } elseif ($action === 'ordrar.boka') {
            $stop = $solar ? 'bestall' : 'fakturering';
        } elseif ($action === 'ordrar.fortnox') {
            $stop = 'fakturering';
        }
        if ($action !== 'ordrar.staff_owner' && is_array($purchase) && flow_ordrar_identity_missing($purchase) !== [] && trim((string) ($purchase['fortnox_order'] ?? '')) === '') {
            $stop = 'bekrafta';
        }
        $stop = flow_ordrar_keep_status_stop($action, $stop);
        $urlExtra = [
            'id' => $id,
            'co' => $company,
            'flash' => $flash !== '' ? $flash : null,
            'stop' => $stop,
        ];
        if ($action === 'ordrar.staff_owner') {
            foreach (flow_ordrar_context_params($company) as $key => $value) {
                $urlExtra[$key] = $value;
            }
        }
        return flow_ordrar_url($urlExtra);
    }
    if (str_starts_with($action, 'purchase.')) {
        $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
        $id = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
        $company = is_array($purchase)
            ? (string) ($purchase['company'] ?? flow_selected_company())
            : flow_selected_company();
        if ($action === 'purchase.save' && is_array($purchase) && !empty($purchase['done'])) {
            return flow_reminders_url([
                'flash' => $flash,
                'open' => $id,
                'co' => $company,
            ]);
        }
        $step = $action === 'purchase.save' ? 2 : 1;
        return flow_purchase_url([
            'id' => $id,
            'step' => $step,
            'co' => $company,
            'flash' => $flash !== '' ? $flash : null,
        ]);
    }
    if ($action === 'reminder.restore') {
        return flow_reminders_url(['v' => 'raderade', 'flash' => $flash, 'open' => null]);
    }
    if ($action === 'booking.remind') {
        return flow_reminders_url(['flash' => $flash, 'open' => null]);
    }
    if (str_starts_with($action, 'outlook.') || str_starts_with($action, 'booking.') || $page === 'bookings') {
        $q['p'] = 'bookings';
        if (isset($_GET['w'])) {
            $q['w'] = (string) $_GET['w'];
        }
        if (isset($_GET['d'])) {
            $q['d'] = (string) $_GET['d'];
        }
        foreach (flow_filter_url_params(flow_booking_who_filter(), flow_booking_job_filter()) as $filterKey => $filterValue) {
            $q[$filterKey] = $filterValue;
        }
        $q['co'] = flow_selected_company();
        if (flow_booking_view() === 'month') {
            $q['view'] = 'month';
        } elseif (flow_booking_view() === 'day') {
            $q['view'] = 'day';
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if (str_starts_with($action, 'inkop.')) {
        return function_exists('flow_inkop_after_action_url') ? flow_inkop_after_action_url() : flow_url('index.php?p=links');
    }
    if ($action === 'sack.send') {
        return flow_url('index.php?' . http_build_query([
            'p' => 'sack',
            'flash' => $flash !== '' ? $flash : null,
        ]));
    }
    if ($action === 'crm.set_relation') {
        $id = trim((string) ($GLOBALS['_FLOW_LAST_ROW']['id'] ?? $_POST['id'] ?? ''));

        return flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $id !== '' ? $id : null, 'flash' => $flash !== '' ? $flash : null]));
    }
    if ($action === 'kontakter.dedupe_avfarda') {
        return flow_url('index.php?p=kontakter&dubbletter=1'); // tillbaka till granskningen, ingen toast
    }
    if ($action === 'kontakter.restore') {
        // Återställd kontakt syns i listan över raderade, inte på kontaktkortet.
        return flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'v' => 'raderade', 'flash' => $flash !== '' ? $flash : null]));
    }
    if (str_starts_with($action, 'kontakter.')) {
        $id = trim((string) ($GLOBALS['_FLOW_LAST_ROW']['id'] ?? $_POST['id'] ?? ''));
        $q = ['p' => 'kontakter'];
        if ($id !== '') {
            $q['id'] = $id;
        }
        if ($flash !== '') {
            $q['flash'] = $flash;
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if (str_starts_with($action, 'notes.')) {
        $last = $GLOBALS['_FLOW_LAST_ROW'] ?? null;
        $id = is_array($last) ? (int) ($last['id'] ?? 0) : (int) ($_POST['id'] ?? 0);
        $q = ['p' => 'notes'];
        if ($id > 0) {
            $q['id'] = $id;
        }
        if ($flash !== '') {
            $q['flash'] = $flash;
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if ($page === 'offert' || str_starts_with($action, 'offert.')) {
        return flow_url('index.php?' . http_build_query(['p' => 'offert', 'flash' => $flash]));
    }
    if ($page === 'zapier') {
        return flow_url('index.php?' . http_build_query(['p' => 'zapier', 'flash' => $flash]));
    }
    if ($page === 'bugg' || str_starts_with($action, 'bugg.')) {
        $q = ['p' => 'fel', 'flik' => 'bugg'];
        if ($flash !== '') {
            $q['flash'] = $flash;
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if ($action === 'reminder.tag' && !empty($GLOBALS['_FLOW_OPEN_ORDRAR'])) {
        $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
        $id = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
        $company = is_array($purchase)
            ? (string) ($purchase['company'] ?? flow_selected_company())
            : flow_selected_company();
        return flow_ordrar_url([
            'id' => $id,
            'co' => $company,
            'flash' => $flash !== '' ? $flash : null,
            'stop' => 'bekrafta',
        ]);
    }
    $extra = ['flash' => $flash, 'open' => null];
    if ($action === 'reminder.create') {
        $last = $GLOBALS['_FLOW_LAST_ROW'] ?? null;
        if (is_array($last) && (int) ($last['id'] ?? 0) > 0) {
            $extra = function_exists('flow_reminder_create_query_extra')
                ? array_merge($extra, flow_reminder_create_query_extra($last))
                : array_merge($extra, flow_reminder_saved_query($last));
            $extra['flash'] = $flash;
        }
    } elseif (str_starts_with($action, 'reminder.')) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $extra['open'] = $id;
        }
    }
    return flow_reminders_url($extra);
}

function flow_render_page(FlowStore $store, string $page, ?string $flash, ?string $error): void
{
    if (function_exists('flow_timing_render')) {
        flow_timing_render();
    }
    $flash = flow_flash_text($flash ?: (isset($_GET['flash']) ? (string) $_GET['flash'] : null));

    if ($page === 'reminder') {
        $id = (int) ($_GET['id'] ?? 0);
        $to = flow_reminders_url(['open' => $id > 0 ? $id : null]);
        flow_redirect($to);
    }

    if ($page === 'outlook') {
        flow_redirect(flow_bookings_url());
    }

    if ($page === 'arenden') { // Sälj & drift: Ärenden (src/pages/arenden.php). Bara kund med Sälj & drift.
        require_once __DIR__ . '/src/deals.php';
        require_once __DIR__ . '/src/cases.php';
        if (!flow_cases_enabled()) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not found\n";
            return;
        }
        if ((string) ($_GET['intent'] ?? '') === 'kontakt') {
            flow_json(['ok' => true, 'hits' => flow_deal_contact_search((string) ($_GET['q'] ?? ''), 8)]);
        }
        $body = require __DIR__ . '/src/pages/arenden.php';
        flow_layout(flow_reminders_app_name() . ' · FLOW', 'arenden', $body);
        return;
    }

    if ($page === 'affarer') { // Sälj & drift: Affärer (src/pages/affarer.php). Bara kund med Sälj & drift, annars som en okänd sida.
        require_once __DIR__ . '/src/deals.php';
        require_once __DIR__ . '/src/cases.php';
        if (!flow_deals_enabled()) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not found\n";
            return;
        }
        if ((string) ($_GET['intent'] ?? '') === 'kontakt') { // dialogens kontaktsök: bara id, namn och plats, tenant-scopat
            flow_json(['ok' => true, 'hits' => flow_deal_contact_search((string) ($_GET['q'] ?? ''), 8)]);
        }
        $body = require __DIR__ . '/src/pages/affarer.php';
        flow_layout(flow_reminders_app_name() . ' · FLOW', 'affarer', $body);
        return;
    }

    if ($page === 'bookings') {
        flow_booking_http_page($store, $flash, $error);
        return;
    }


    if (flow_ext_page_render($page, $store, $flash, $error)) { // kundens sida (krok pages, nyckeln render): Kalkyl för Flow
        return;
    }

    if ($page === 'floden' && flow_nav_core_menu()) { // kärnsidan för kund utan eget flöde
        flow_layout('Flöden · Flowstack', 'floden', flow_flode_empty_page_html());
        return;
    }
    // Administrativt flöde: kopia av Ordrar för kunder utan order_flow (src/adminflode/AdminFlodePage.php).
    if ($page === 'flode') {
        require_once __DIR__ . '/src/adminflode/AdminFlodePage.php';
        af_flode_render($store, $page, $flash, $error);
        return;
    }
    if ($page === 'ordrar') {
        // Ordrar kräver Inköpsmodulen (kunder/flow/ordrar.php anropar flow_purchase_*), etapp 11f.
        if (!flow_ext_module_active('purchase.php') || !function_exists('flow_purchase_all')) {
            flow_app_module_off_page();
        }
        // Föranmälan-PDF (kunder/flow/foranmalan_pdf.php) finns bara för kunden som har katalognyckeln foranmalan_pdf.
        if ((string) ($_GET['foranmalan_pdf'] ?? '') === '1' && flow_ext_catalog_has('foranmalan_pdf')) {
            if (!function_exists('flow_foranmalan_pdf_staff_download')) {
                require_once __DIR__ . '/src/foranmalan_pdf.php';
            }
            flow_foranmalan_pdf_staff_download((int) ($_GET['id'] ?? 0));
            exit;
        }
        // Anteckningsbild: bara inloggade med rätt till orderns bolag (flow_onote_serve avslutar själv).
        if (isset($_GET['anteckning_bild']) && in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
            flow_onote_serve((int) $_GET['anteckning_bild']);
        }
        // Alltid nya vyn (v3). Gamla ?v=2/?v=old och sparat sessionsval rensas och landar i v3.
        $ordrarV3 = flow_ordrar_v3_mode();
        if (array_key_exists('klart', $_GET)) {
            $q = $_GET;
            unset($q['klart']);
            $q['p'] = 'ordrar';
            flow_redirect(flow_url('index.php?' . http_build_query($q)));
        }
        $company = flow_selected_company();
        $openId = (int) ($_GET['id'] ?? $_GET['open'] ?? 0);
        $flowOrdrarYield = false;
        if ($openId > 0
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && PHP_SAPI !== 'cli'
            && PHP_SAPI !== 'phpdbg'
            && function_exists('flow_release_session')
            && session_status() === PHP_SESSION_ACTIVE) {
            // F5 skickar anteckningens keepalive samtidigt som sidhämtningen.
            // Släpp låset så sparningen hinner skrivas innan ordern läses.
            flow_release_session();
            $flowOrdrarYield = true;
        }
        try {
        $open = $openId > 0 && function_exists('flow_ordrar_visible_get') ? flow_ordrar_visible_get($openId) : ($openId > 0 ? flow_purchase_get($openId) : null);
        if (is_array($open) && (string) ($_GET['fortnox_kontroll'] ?? '') === '1'
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            // Bara läsning: Fortnox-orderns rader, summor och ansökan per person.
            flow_json(flow_ordrar_fortnox_kontroll($open));
        }
        if (is_array($open) && (string) ($_GET['seom_pdf'] ?? '') === '1'
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && flow_ext_catalog_has('fullmakt_automatik')
            && function_exists('flow_seom_pdf_download')) {
            // Bara läsning: SEOM-blanketten ur ordern. Mejlar, skriver och sparar inget.
            flow_seom_pdf_download($open);
        }
        if (is_array($open) && (string) ($_GET['seom_signed_pdf'] ?? '') === '1'
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && flow_ext_catalog_has('fullmakt_automatik')) {
            // Bara läsning: den signerade SEOM-blanketten (&test=1: testsigneringen). Skriver inget.
            flow_ext_require('seom_esign.php');
            if (function_exists('flow_seom_esign_download')) {
                flow_seom_esign_download($open, (string) ($_GET['test'] ?? '') === '1');
            }
        }
        if (is_array($open)) {
            $company = flow_normalize_company($open['company'] ?? $company) ?? $company;
        }
        $GLOBALS['_FLOW_ORDRAR_V3'] = $ordrarV3 && is_array($open) && $openId > 0 && flow_ordrar_v3_supports($open);
        $wantStop = flow_ordrar_requested_stop();
        $flowOrdrarStarted = microtime(true);
        if ($openId > 0 && !is_array($open)) {
            $open = function_exists('flow_ordrar_visible_get') ? flow_ordrar_visible_get($openId) : flow_purchase_get($openId);
        }
        if ($openId > 0 && !is_array($open)) {
            $back = flow_ordrar_url(['co' => $company] + flow_ordrar_context_params($company));
            $body = '<section class="ordrar is-open" data-v3-root data-id="' . $openId . '">'
                . '<a class="v3-back" href="' . e($back) . '">← Tillbaka</a>'
                . '<h1>Ordern hittades inte</h1></section>';
            flow_timing_span('order', microtime(true) - $flowOrdrarStarted);
            flow_layout('Ordrar · FLOW', 'ordrar', $body);
            return;
        }
        $ordrarRefresh = (string) ($_GET['refresh'] ?? '') === '1';
        // Vanlig öppning läser sparad data. Lantmäteriet och ArcGIS köas till tick, även på Uppdatera.
        if (!$ordrarRefresh && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && function_exists('flow_ordrar_external_live')) {
            flow_ordrar_external_live(false);
        } elseif ($ordrarRefresh && function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
            flow_ordrar_external_live(false);
            if (function_exists('flow_external_enqueue') && $openId > 0) {
                flow_external_enqueue('order-lookup', ['id' => $openId]);
            }
        }
        if (is_array($open)) {
            $reminder = flow_ordrar_reminder_for_row($open, $openId);
            $allowLookup = $ordrarRefresh && flow_ordrar_identity_missing($open) !== [];
            $open = flow_ordrar_prepare_open_identity($open, is_array($reminder) ? $reminder : null, $allowLookup);
            if ($ordrarRefresh) {
                $open = flow_ordrar_persist_postnummer($open, is_array($reminder) ? $reminder : null);
            }
            // P-8: shopnumret som tidigare skrevs här syns vid nästa tick, eller efter en sparande POST.
            if ($ordrarRefresh) {
                $open = flow_ordrar_sync_matched_owner($open, $reminder);
                // Hela ägarlistan från uppslaget ersätter automatiska ägare (handskrivna lämnas).
                $open = flow_ordrar_sync_lookup_owners($open, is_array($reminder) ? $reminder : null);
            }
        }
        $openKind = is_array($open) ? (flow_purchase_normalize_kind($open['kind'] ?? '') ?? '') : '';
        $openSolar = $openKind === 'batteri' || $openKind === 'sol';
        if (is_array($open)
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && $wantStop !== 'bekrafta'
            && (string) ($_POST['action'] ?? '') !== 'ordrar.objekt'
            && ($openSolar || trim((string) ($open['fortnox_order'] ?? '')) === '')) {
            try {
                $wasBooked = flow_ordrar_is_booked($open);
                $open = flow_ordrar_maybe_book_current($store, $open, $error);
                if (!$wasBooked && flow_ordrar_is_booked($open)) {
                    $land = 'fakturering';
                    if ($openSolar && !flow_ordrar_bestalld($open)) {
                        $land = 'bestall';
                    }
                    flow_redirect(flow_ordrar_url([
                        'id' => (int) ($open['reminder_id'] ?? $openId),
                        'co' => $company,
                        'flash' => 'Bokad.',
                        'stop' => $land,
                    ]));
                }
            } catch (Throwable $e) {
                $error = $e->getMessage() !== '' ? $e->getMessage() : 'Bokningen misslyckades.';
                flow_log_app_error('ordrar', $error);
            }
        }
        if (!$ordrarRefresh && function_exists('flow_ordrar_external_live')) {
            flow_ordrar_external_live(false);
        }
        if (is_array($open) && $error && (string) ($_POST['action'] ?? '') === 'ordrar.objekt') {
            // Visa det som skrevs så felet kan rättas. Sparas inte.
            $GLOBALS['_FLOW_OBJEKT_POSTED'] = [
                'fastighetsbeteckning' => (string) ($_POST['objekt_fastighetsbeteckning'] ?? ($open['fastighetsbeteckning'] ?? '')),
            ];
        }
        if (is_array($open) && $error && (string) ($_POST['action'] ?? '') === 'ordrar.batterisol') {
            foreach (['kwh', 'vaxelriktare', 'anlaggnings_id'] as $key) {
                $posted = (string) ($_POST[$key] ?? '');
                if ($key === 'anlaggnings_id') {
                    $posted = flow_ordrar_anlaggnings_id_digits($posted);
                } else {
                    $posted = trim($posted);
                }
                if ($posted !== '') {
                    $open[$key] = $posted;
                }
            }
            $postedKundpris = trim((string) ($_POST['kundpris'] ?? ''));
            $postedPrice = (int) round(flow_purchase_amount($postedKundpris));
            if ($postedPrice > 0) {
                $open['kundpris'] = $postedPrice;
                unset($open['kundpris_text']);
            } elseif ($postedKundpris !== '') {
                $open['kundpris_text'] = $postedKundpris;
            }
        }
        if ($openId > 0 && !flow_ordrar_view_shared()) {
            $rows = [];
            $klartRows = [];
        } else {
            // B-021: CSRF och who/job skrivs först. Listan håller inte sessionslåset.
            if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'
                && function_exists('flow_release_session')
                && session_status() === PHP_SESSION_ACTIVE) {
                if (function_exists('flow_csrf_session_token')) {
                    flow_csrf_session_token();
                }
                if (function_exists('flow_csrf_token')) {
                    flow_csrf_token();
                }
                if (function_exists('flow_filter_from_request')) {
                    flow_filter_from_request($company, true);
                }
                flow_release_session();
            }
            // Listan läses i sidan, efter att låset släppts. Öppna ordrar är
            // list_json. Allt klart skärs i SQL när inget filter ligger på.
            $rows = [];
            $klartRows = [];
        }
        $sharedV3 = $ordrarV3 && flow_ordrar_view_shared();
        $sharedAuto = $ordrarV3 && flow_ordrar_view() === 'lista' && $openId <= 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && (string) ($_GET['intent'] ?? '') !== 'rows';
        if ($sharedV3 && $openId > 0 && is_array($open) && flow_ordrar_v3_supports($open)) {
            // Delad vy: listan till vänster, ordern (v3) till höger. Samma sida, samma formulär och skript.
            $sharedOpen = $open;
            $GLOBALS['_FLOW_ORDRAR_LIST_ONLY'] = true;
            $GLOBALS['_FLOW_ORDRAR_SEL_ID'] = $openId;
            $open = null;
            $listBody = require __DIR__ . '/src/pages/ordrar.php';
            $open = $sharedOpen;
            $GLOBALS['_FLOW_ORDRAR_V3'] = true;
            $body = flow_ordrar_shared_wrap($listBody, require __DIR__ . '/src/pages/ordrar_v3.php', false);
        } elseif ($sharedAuto) {
            // Inget id: listan ritas, och första öppna raden visas i högerkolumnen (bara läsning, inga uppslag).
            // Mobil och smal skärm döljer den med CSS och visar bara listan.
            $GLOBALS['_FLOW_ORDRAR_LIST_ONLY'] = true;
            $GLOBALS['_FLOW_ORDRAR_SEL_FIRST'] = true;
            $open = null;
            $listBody = require __DIR__ . '/src/pages/ordrar.php';
            $orderBody = '';
            // Formulärmål och data-self i ordern ska behålla den delade vyn efter en åtgärd.
            $_GET['view'] = 'lista';
            $autoId = (int) ($GLOBALS['_FLOW_ORDRAR_FIRST_ID'] ?? 0);
            if ($autoId > 0 && function_exists('flow_bootstrap_use_lazy') && flow_bootstrap_use_lazy()) {
                // Samma moduler som ?id= (flow_bootstrap_ordrar_card_request), annars saknas t.ex. fullmaktsläget.
                flow_bootstrap_load_files(flow_bootstrap_legacy_files());
            }
            $autoOpen = $autoId > 0 ? flow_ordrar_visible_get($autoId) : null;
            if (is_array($autoOpen) && flow_ordrar_v3_supports($autoOpen)) {
                $company = flow_normalize_company($autoOpen['company'] ?? $company) ?? $company;
                $reminder = flow_ordrar_reminder_for_row($autoOpen, $autoId);
                // Ren läsning: samma identitet som med id, men inget sparas (GET där ordern inte öppnats).
                $open = flow_ordrar_prepare_open_identity($autoOpen, is_array($reminder) ? $reminder : null, false, false);
                $openId = $autoId;
                $flash = null;
                $error = null;
                $GLOBALS['_FLOW_ORDRAR_V3'] = true;
                $orderBody = require __DIR__ . '/src/pages/ordrar_v3.php';
            }
            $body = flow_ordrar_shared_wrap($listBody, $orderBody, true);
        } elseif ($ordrarV3 && is_array($open) && $openId > 0 && flow_ordrar_v3_supports($open)) {
            $body = require __DIR__ . '/src/pages/ordrar_v3.php';
        } else {
            $body = require __DIR__ . '/src/pages/ordrar.php';
            if ($ordrarV3 && is_array($open) && $openId > 0) {
                $body = flow_ordrar_v3_fallback_note($openId, $company) . $body;
            }
        }
        flow_timing_span($openId > 0 ? 'order' : 'ordrar', microtime(true) - $flowOrdrarStarted);
        flow_layout('Ordrar · FLOW', 'ordrar', $body);
        } finally {
            if (!empty($flowOrdrarYield) && function_exists('flow_session_resume')) {
                flow_session_resume();
            }
        }
        return;
    }

    if ($page === 'links') {
        $body = require __DIR__ . '/src/pages/links.php';
        flow_layout('Länkar · FLOW', 'links', $body);
        return;
    }

    if ($page === 'inloggdiag') {
        if (!function_exists('flow_login_diag_allowed') || !flow_login_diag_allowed()) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'Bara admin.';
            return;
        }
        $body = require __DIR__ . '/src/pages/inloggningar.php';
        flow_layout('Användare · FLOW', 'links', $body);
        return;
    }

    if ($page === 'offertutskick') {
        if (!flow_offert_utskick_allowed()) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'Bara admin.';
            return;
        }
        if (flow_utskick_should_redirect($page)) {
            flow_redirect(flow_utskick_legacy_target($page), 302);
        }
        flow_utskick_render('offerter', null, [], 'utskick');
    }

    if ($page === 'notiser') {
        if ((string) ($_GET['fil'] ?? '') !== '') {
            require_once __DIR__ . '/src/notiser/NotisApi.php';
            flow_notiser_http_file((string) $_GET['fil']);
            return;
        }
        if (flow_utskick_should_redirect($page)) {
            flow_redirect(flow_utskick_legacy_target($page), 302);
        }
        flow_utskick_render('notiser', null, [], 'notiser');
    }

    if ($page === 'utskick') {
        if (isset($_GET['mallfil'])) {
            // «Öppna» på en bilaga i Offertmallar. Funktionen kontrollerar admin och avslutar själv.
            require_once __DIR__ . '/src/offert_mall_redigera.php';
            flow_offert_mall_skicka_fil((string) $_GET['mallfil']);
        }
        if ((string) ($_GET['intent'] ?? '') === 'antal' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
            require_once __DIR__ . '/src/utskick_gate.php';
            require_once __DIR__ . '/src/utskick_audience.php';
            flow_json(flow_utskick_audience_intent());
        }
        flow_utskick_render(flow_utskick_normalize_flik((string) ($_GET['flik'] ?? 'alla')), null, [], 'utskick');
    }

    if ($page === 'fullmakter') {
        require_once __DIR__ . '/src/fullmakt_signed.php';
        require_once __DIR__ . '/src/esign.php';
        $part = trim((string) ($_GET['esign_part'] ?? ''));
        if ($part !== '') {
            flow_esign_more_response($part);
        }
        if (($_GET['intent'] ?? '') === 'kontakt') {
            $sok = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
            flow_json(flow_esign_contact_answer($sok('q'), $sok('cid')));
        }
        $vis = trim((string) ($_GET['vis'] ?? ''));
        if ($vis !== '') {
            flow_esign_send_pdf($vis, false, trim((string) ($_GET['raw'] ?? '')) === '1');
        }
        $hamta = trim((string) ($_GET['hamta'] ?? ''));
        if ($hamta !== '') {
            flow_esign_send_pdf($hamta, true);
        }
        $GLOBALS['_FLOW_ESIGN_PAGE'] = true;
        $body = require __DIR__ . '/src/pages/fullmakter.php';
        flow_layout('E-signering · FLOW', 'links', $body);
        return;
    }

    if ($page === 'hjalp') {
        require_once __DIR__ . '/src/hjalp.php';
        if (is_string($_GET['media'] ?? null)) {
            hjalp_media_send($_GET['media']);
        }
        if (($_GET['format'] ?? '') === 'json') {
            hjalp_json_sok();
        }
        $body = require __DIR__ . '/src/pages/hjalp.php';
        flow_layout('Hjälp · FLOW', 'hjalp', $body);
        return;
    }

    if ($page === 'notes') {
        require_once __DIR__ . '/src/notes/NotesApi.php';
        flow_notes_http_page($error);
        return;
    }

    if ($page === 'sack' && flow_ext_catalog_has('sack')) {
        if ((string) ($_GET['intent'] ?? '') === 'search') {
            $company = flow_normalize_company($_GET['co'] ?? null) ?? flow_selected_company();
            // Påminnelser, kontakter och ordrar. En källa som fallerar står i "errors" (loggas), resten svarar.
            $found = flow_sack_search($store, (string) ($_GET['q'] ?? ''), $company);
            flow_json([
                'ok' => true,
                'hits' => $found['hits'],
                'errors' => $found['errors'],
            ]);
        }
        $searchUrl = flow_url('index.php?p=sack&intent=search');
        $backUrl = flow_url('index.php?p=links');
        $body = require __DIR__ . '/src/pages/sack.php';
        flow_layout('Hämtning av säck · FLOW', 'sack', $body);
        return;
    }

    if ($page === 'kontakter' && strtolower(trim((string) ($_GET['v'] ?? ''))) === 'raderade') {
        require_once __DIR__ . '/src/kontakter/papperskorg.php';
        flow_csrf_session_token();
        flow_csrf_token();
        flow_layout('Raderade kontakter · FLOW', 'kontakter', flow_kontakter_trash_page_html($flash, null));
        return;
    }

    if ($page === 'kontakter') {
        $body = require __DIR__ . '/src/pages/kontakter.php';
        flow_layout('Kontakter · FLOW', 'kontakter', $body);
        return;
    }

    if ($page === 'inkorg-kontakter' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && function_exists('flow_inkorg_contacts_archived') && flow_inkorg_contacts_archived()) {
        $query = ['p' => 'kontakter'];
        $cid = trim((string) ($_GET['c'] ?? ''));
        if ($cid !== '' && !str_starts_with($cid, 'kt_') && function_exists('flow_kontakter_load') && function_exists('flow_kontakt_migrate_already')) {
            $found = flow_kontakt_migrate_already(flow_kontakter_load(), $cid);
            if ($found !== null) {
                $cid = $found;
            }
        }
        if ($cid !== '') {
            $query['id'] = $cid;
        }
        $seek = trim((string) ($_GET['q'] ?? ''));
        if ($seek !== '') {
            $query['q'] = $seek;
        }
        if ((string) ($_GET['ny'] ?? '') !== '') {
            $query['ny'] = '1';
        }
        if (trim((string) ($_GET['flash'] ?? '')) !== '') {
            $query['flash'] = trim((string) $_GET['flash']);
        }
        flow_redirect(flow_url('index.php?' . http_build_query($query)), 302);
    }

    if ($page === 'inkorg-regler' && (!function_exists('flow_is_admin') || !flow_is_admin())) {
        $body = '<section class="apple-app"><h1 class="crm-title">Regler</h1><p class="ink-muted">Inte behörig.</p></section>';
        flow_layout('Regler · FLOW', 'inkorg', $body);
        return;
    }

    if (in_array($page, ['inkorg', 'inkorg-regler', 'inkorg-vyer', 'inkorg-svar', 'inkorg-kontakter'], true)) {
        $file = ['inkorg' => 'inkorg.php', 'inkorg-regler' => 'inkorg_regler.php', 'inkorg-vyer' => 'inkorg_vyer.php', 'inkorg-svar' => 'inkorg_svar.php', 'inkorg-kontakter' => 'inkorg_kontakter.php'][$page];
        $body = require __DIR__ . '/src/pages/' . $file;
        flow_layout(['inkorg' => 'Inkorg', 'inkorg-regler' => 'Regler', 'inkorg-vyer' => 'Vyer och etiketter', 'inkorg-svar' => 'Färdiga svar', 'inkorg-kontakter' => 'Kontakter'][$page] . ' · FLOW', $page, $body);
        return;
    }

    if ($page === 'logg' || $page === 'bugg' || $page === 'fel') {
        if ($page === 'bugg' && trim((string) ($_GET['file'] ?? '')) !== '') {
            flow_bug_send_file(trim((string) $_GET['file']));
        }
        if (flow_fel_should_redirect($page)) {
            flow_redirect(flow_fel_legacy_target($page), 302);
        }
        // Åtkomstskärpning (gäller alla kunder): icke-admin får bara Felanmälan (flik=bugg). Utan flik öppnas formuläret.
        if (!flow_is_admin() && $page === 'fel' && !isset($_GET['flik'])) {
            $_GET['flik'] = 'bugg';
        }
        $felFlik = flow_fel_active_flik($page);
        $felGuest = function_exists('flow_demo_open_active') && flow_demo_open_active(); // demogästen ser den begränsade kundvyn av loggen
        if (($felFlik === 'db' || ($felFlik === 'logg' && !$felGuest)) && !flow_is_admin()) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'Bara admin.';
            return;
        }
        if (!is_file(__DIR__ . '/src/platform_status/PlatformStatusDomain.php')) { http_response_code(404); echo 'Sidan finns inte.'; return; } require_once __DIR__ . '/src/platform_status/PlatformStatusDomain.php';
        if ($felFlik === 'db' && !flow_status_scope()['platform']) {
            flow_redirect(flow_url('index.php?p=fel&flik=logg'), 302); // Databas finns bara för plattformsadmin på app.example.com, inte i demon
        }
        if ($felFlik === 'logg' && ($_GET['tenant_selftest'] ?? '') === '1' && flow_is_admin()) {
            require_once __DIR__ . '/src/tenant.php';
            flow_tenant_selftest(); // torr, resultatet hamnar i felloggen nedan
        }
        $entries = [];
        if ($felFlik === 'logg') {
            // Scopet avgörs på servern: plattform = allt + filter; annars bara egna röda fel ≤48 h, GET vidgar aldrig.
            $felScope = flow_status_scope();
            $entries = flow_fellogg_entries_for($felScope, $_GET, 200);
            if (function_exists('flow_inkorg_misclass_public')) {
                $mis = flow_inkorg_misclass_public();
                $mis = $felScope['platform'] ? $mis : flow_fellogg_customer_misclass($mis, $felScope); // missar hämtas redan tenant-bundet
                $entries = array_merge($mis, $entries);
            }
        }
        $felEmbedded = true;
        $body = require __DIR__ . '/src/pages/fel.php';
        flow_layout('Fel och buggar · FLOW', 'links', $body);
        return;
    }

    if ($page === 'purchase' && flow_ext_module_active('purchase.php') && function_exists('flow_purchase_get')) { // bara Flow (etapp 11f); andra kunder faller till okänd sida
        $id = (int) ($_GET['id'] ?? 0);
        $reminder = $id > 0 ? flow_get_reminder($store, $id) : null;
        $purchase = $id > 0 ? flow_purchase_get($id) : null;
        if (!$reminder || !$purchase) {
            flow_redirect(flow_reminders_url(['open' => $id > 0 ? $id : null]));
        }
        $step = (int) ($_GET['step'] ?? ($purchase['step'] ?? 1));
        $label = flow_purchase_kind_label((string) ($purchase['kind'] ?? ''));
        $body = require __DIR__ . '/src/pages/purchase.php'; // skal till kunder/flow/pages/purchase.php
        flow_layout(($label !== '' ? $label : 'Köp') . ' · FLOW', 'purchase', $body);
        return;
    }

    if ($page === 'zapier') {
        flow_render_zapier_page($store, $flash);
        return;
    }

    $nyExisting = function_exists('flow_reminder_ny_existing_url') ? flow_reminder_ny_existing_url() : '';
    if ($nyExisting !== '') {
        flow_redirect($nyExisting);
    }

    $flowRemStarted = microtime(true);
    if ((string) ($_GET['intent'] ?? '') === 'card') {
        $card = flow_reminder_card_payload($store);
        flow_timing_span('rem_card', microtime(true) - $flowRemStarted);
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_json($card, !empty($card['ok']) ? 200 : 404);
    }
    if ((string) ($_GET['intent'] ?? '') === 'side' && function_exists('flow_pam_side_payload')) {
        $side = flow_pam_side_payload($store);
        flow_timing_span('rem_side', microtime(true) - $flowRemStarted);
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_json($side, !empty($side['ok']) ? 200 : 404);
    }
    $GLOBALS['_FLOW_REMINDER_LIST_DIAG'] = true;
    // Listrendering gör aldrig Lantmäteriet-uppslag (ort sätts av efter-svar-uppslaget, tick och kön). Ortens tidsbox är undantagen.
    // Gäller resten av requesten, även arbete efter svaret. Nollas inte: ortens tidsbox och kön är undantagna (flow_lm_request_cap) och svaret avslutar requesten.
    $GLOBALS['_FLOW_LM_FOREGROUND_MAX'] = 0;
    if ((string) ($_GET['intent'] ?? '') !== 'more') {
        flow_reminders_apply_open($store);
    }
    $reminderCompany = flow_selected_company();
    $reminderWho = flow_reminder_who_filter();
    // Länkar och formulär efter sessionsläppet använder det här värdet.
    $GLOBALS['_FLOW_REMINDER_WHO_FOR_URL'] = $reminderWho;
    $flash = flow_flash_text($flash);
    flow_csrf_session_token();
    flow_csrf_token();
    flow_release_session();
    if (strtolower(trim((string) ($_GET['v'] ?? ''))) === 'raderade' && (string) ($_GET['intent'] ?? '') === '') {
        flow_layout(flow_reminders_app_name() . ' · FLOW', 'reminders', flow_reminder_trash_page_html($store, $flash, $error ?? null));
        exit;
    }
    $search = trim((string) ($_GET['q'] ?? ''));
    // Hela bolaget först när sök behöver anteckning och kontaktnamn.
    // Utan sök läses sidan i SQL. Korten hämtar sin anteckning efter sidbrytningen.
    $view = flow_reminder_view();
    $tagFilter = flow_reminder_tag_filter();
    $scope = flow_reminder_list_scope($view, $tagFilter, $search);
    $view = $scope['view'];
    $tagFilter = is_array($scope['tag']) ? $scope['tag'] : flow_reminder_tag_mode($scope['tag']);
    $activeTag = $tagFilter['mode'] === 'tag' ? $tagFilter['tag'] : null;
    $tags = flow_tag_catalog($store);
    $intent = (string) ($_GET['intent'] ?? '');
    $searchFallback = false;
    $widenLabel = [];
    require_once __DIR__ . '/src/search/flow_search_quick.php';
    $widenScope = flow_search_scope(isset($_GET['scope']) ? (string) $_GET['scope'] : null);
    $whoCountsReady = null;
    $sqlPack = null;
    if ($search === '' && $store instanceof FlowPdoStore) {
        $pageOffset = $intent === 'sync' ? 0 : max(0, (int) ($_GET['offset'] ?? 0));
        $pageLimit = flow_reminder_draw_limit((int) ($_GET['n'] ?? 0), $intent);
        $pageOpen = $intent === 'more' ? 0 : flow_reminder_open_id();
        try {
            $flowSqlStarted = microtime(true);
            $sqlPack = flow_reminders_sql_pack(
                $store,
                $reminderCompany,
                $reminderWho,
                $view,
                $tagFilter,
                $pageOffset,
                $pageLimit,
                $pageOpen,
                $intent !== 'pulse'
            );
            if (function_exists('flow_timing_span')) {
                flow_timing_span('rem_sql', microtime(true) - $flowSqlStarted);
            }
        } catch (Throwable $e) {
            $sqlPack = null;
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('reminders', 'sql-sidan föll tillbaka', []);
            }
        }
    }
    if (is_array($sqlPack)) {
        $remindersAll = [];
        $reminders = [];
        $counts = $sqlPack['counts'];
        $whoCountsReady = $sqlPack['who'];
        $page = [
            'rows' => $sqlPack['rows'],
            'total' => $sqlPack['total'],
            'offset' => $sqlPack['offset'],
            'next' => $sqlPack['next'],
        ];
        if ($intent === 'more' && !flow_reminder_view_paged($view, $search)) {
            $page['rows'] = [];
        }
    } else {
        $flowRemSpanT = microtime(true);
        $remindersAll = flow_reminders_load_company($store, $reminderCompany, $search);
        flow_timing_span('rem_load', microtime(true) - $flowRemSpanT);
        $flowRemSpanT = microtime(true);
        $reminders = flow_filter_reminders_scope($remindersAll, $reminderCompany, $reminderWho);
        flow_timing_span('rem_scope', microtime(true) - $flowRemSpanT);
        $flowRemSpanT = microtime(true);
        $visible = flow_filter_reminders($reminders, $view, $tagFilter, $search);
        $countRows = $reminders;
        if ($search !== '' && $reminderWho !== null && flow_search_widen($widenScope, count($visible))) {
            // Steg 2 i samma anrop: egna först, sedan andras. Filtret är per rad, så de egna filtreras inte en gång till.
            // shortcut: steg 2 använder den redan fullt laddade bolagslistan (ingen SQL-kandidatfråga än), upgrade med search_doc-spåret.
            $wider = flow_reminder_search_fallback(flow_reminder_rows_outside_scope($remindersAll, $reminders), $view, $tagFilter, $search);
            foreach ($wider as $wRow) {
                $widenLabel[(int) ($wRow['id'] ?? 0)] = flow_search_label(!empty($wRow['completed_at']), true);
            }
            if ($wider !== []) {
                // Räknarna byts till hela bolaget bara när egna träffar saknas, som förut.
                if ($visible === []) {
                    $countRows = $remindersAll;
                }
                $visible = array_merge($visible, $wider);
                $searchFallback = true;
            }
        }
        flow_timing_span('rem_filter', microtime(true) - $flowRemSpanT);
        $flowRemSpanT = microtime(true);
        $counts = flow_reminder_counts($countRows, $tagFilter, $search);
        flow_timing_span('rem_counts', microtime(true) - $flowRemSpanT);
        $flowRemSpanT = microtime(true);
        if ($intent === 'more') {
            $page = flow_reminder_page($visible, $view, $search, max(0, (int) ($_GET['offset'] ?? 0)), FLOW_REMINDER_DONE_PAGE);
            if (!flow_reminder_view_paged($view, $search)) {
                $page['rows'] = [];
            }
        } else {
            $page = flow_reminder_page($visible, $view, $search, 0, (int) ($_GET['n'] ?? 0), flow_reminder_open_id());
        }
        flow_timing_span('rem_page', microtime(true) - $flowRemSpanT);
    }
    if ($intent === 'more') {
        header('Cache-Control: no-store');
        $moreRows = flow_reminders_ensure_ort($store, flow_reminders_fill_bodies($store, $page['rows']), false);
        flow_reminder_preload_contacts($moreRows);
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
        flow_json(flow_reminder_sync_payload($moreRows, $counts, $page['total'], $page['next']));
    }
    if ($intent === 'pulse') {
        header('Cache-Control: no-store');
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
        flow_json(flow_reminder_pulse_payload($page['rows'], $counts, (int) $page['total'], $page['next']));
    }
    if ($intent === 'sync' && flow_reminder_sync_stamp_matches((string) ($_GET['stamp'] ?? ''), $page['rows'])) {
        header('Cache-Control: no-store');
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
        flow_json(flow_reminder_pulse_payload($page['rows'], $counts, (int) $page['total'], $page['next']));
    }
    $visibleTotal = $page['total'];
    $visibleNext = $page['next'];
    $flowRemSpanT = microtime(true);
    $visible = flow_reminders_ensure_ort($store, flow_reminders_fill_bodies($store, $page['rows']), false);
    flow_timing_span('rem_ort', microtime(true) - $flowRemSpanT);
    $flowRemSpanT = microtime(true);
    flow_reminder_preload_contacts($visible);
    flow_timing_span('rem_preload', microtime(true) - $flowRemSpanT);
    if ($intent === 'sync') {
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
        header('Cache-Control: no-store');
        flow_json(flow_reminder_sync_payload($visible, $counts, $visibleTotal, $visibleNext));
    }
    $flowRemSpanT = microtime(true);
    $body = require __DIR__ . '/src/pages/reminders.php';
    flow_timing_span('rem_render', microtime(true) - $flowRemSpanT);
    if ($intent === 'page') {
        flow_timing_span('reminders', microtime(true) - $flowRemStarted);
        flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
        // Filter, flikar och sök byter listan utan helsidesladdning.
        header('Cache-Control: no-store');
        $flowRemSpanT = microtime(true);
        $flowRemChromeHtml = function_exists('flow_chrome_company_html') ? flow_chrome_company_html('reminders') : '';
        flow_timing_span('rem_chrome', microtime(true) - $flowRemSpanT);
        flow_json([
            'ok' => true,
            'html' => $body,
            'company' => $flowRemChromeHtml,
        ]);
    }
    flow_timing_span('reminders', microtime(true) - $flowRemStarted);
    flow_reminder_log_slow('reminders', microtime(true) - $flowRemStarted);
    flow_layout(flow_reminders_app_name() . ' · FLOW', 'reminders', $body);
}
