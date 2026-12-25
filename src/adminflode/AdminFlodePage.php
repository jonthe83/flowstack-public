<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

// Kopians filer, i beroendeordning. Flows motsvarande filer laddas av src/ordrar*.php och src/purchase.php; kopian laddar sina egna
// (omdöpta) så att inget krockar. Filerna har bara funktionsdeklarationer och laddas bara när Administrativt flöde används.
require_once __DIR__ . '/purchase_store.php';
require_once __DIR__ . '/purchase.php';
require_once __DIR__ . '/../orders/OrderRepository.php'; // Flows delade ordrar-repository (SQL), som kopian delegerar till
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/orders/integrations.php';
require_once __DIR__ . '/orders/lines.php';
require_once __DIR__ . '/orders/api.php';
require_once __DIR__ . '/ordrar_state_sources.php';
require_once __DIR__ . '/ordrar_restore_state.php';
require_once __DIR__ . '/ordrar_deleted_store.php';
require_once __DIR__ . '/ordrar_fortnox.php';
require_once __DIR__ . '/ordrar_payout.php';
require_once __DIR__ . '/order_panels.php';
require_once __DIR__ . '/ordrar_v3.php';
require_once __DIR__ . '/ordrar.php';
require_once __DIR__ . '/ordrar_restore.php';
require_once __DIR__ . '/ordrar_delete_undo.php';

/**
 * Administrativt flöde: en kopia av Flows Ordrar-vy för kunder utan egen orderkod (order_flow).
 * Genererad ur index.php av scripts/build_router.py (etapp 1). Funktionsnamnen är omdöpta från flow_* till af_*
 * eftersom kundfilerna läses in för alla registrerade kunder i samma process. Flows kod är orörd.
 * Integrationer (Lantmäteriet, Fortnox, Solkoll, AgentApi m.fl.) är avstängda i etapp 1, se AF_ETAPP1_DOLDA.
 */

const AF_ETAPP1_DOLDA = ['lantmateriet', 'fortnox', 'solkoll', 'agent_api', 'ellevio', 'seom', 'foranmalan', 'fullmakt'];

/**
 * Åtgärder som skapar eller skickar externt (Fortnox, bokning, beställning, AgentApi, Solkoll, fullmakt/föranmälan, LM).
 * Nekas i etapp 1 med «Okänd åtgärd.». Undantag: ordrar.slutfor och ordrar.fortnox_utan_bokning är tillåtna, de hoppar över
 * Fortnox-skrivningen när kopplingen saknas (af_ordrar_fortnox_skip_unconnected, ordrar.php). shortcut: listan är manuell och spärrar bara kända ingångar, när integrationerna
 * kopplas in i kopian (etapp 2) görs listan om från kodens anropskedjor.
 */
const AF_NEKADE_ATGARDER = [
    'ordrar.fortnox', 'ordrar.fortnox_retry', 'ordrar.fortnox_uppdatera', 'ordrar.fortnox_ersatt', 'ordrar.fortnox_invoice_owners',
    'ordrar.fakturering', 'ordrar.faktura_makulera', 'ordrar.faktura_kreditera', 'ordrar.payout_retry',
    'ordrar.batterisol', 'ordrar.boka', 'ordrar.boka_bestall', 'ordrar.bestall', 'ordrar.bestall_steg', 'ordrar.advance',
    'ordrar.foranmalan', 'ordrar.foranmalan_resend', 'ordrar.foranmalan-status', 'ordrar.foranmalan_status_live',
    'ordrar.plombbrytning', 'ordrar.seom_customer_send', 'ordrar.seom_esign_create', 'ordrar.seom_esign_send', 'ordrar.seom_esign_test', 'ordrar.seom_esign_test_send', 'ordrar.seom_esign_test_discard', 'ordrar.fullmakt_ny', 'ordrar.fullmakt_resend', 'ordrar.solkoll',
    'order.find', 'order.fastighet_refresh', 'order.fastighet_undo', 'order.fastighet_suggest', 'order.fastighet_preview',
    'order.fastighet_save', 'ordrar.owner_pick_align', 'ordrar.lm_lookup', 'ordrar.lm_refetch',
];

/** Sant när kopian gäller aktuell kund: kunden saknar order_flow (Flow har den och ser inte sidan). */
function af_flode_enabled(): bool
{
    return !flow_ext_has('order_flow');
}

/** Ordrar-kopian kör inga externa anrop i den här begäran (samma krok som Ordrar-sidan). */
function af_flode_no_live(): void
{
    $GLOBALS['_FLOW_ORDRAR_EXTERNAL_LIVE'] = false;
}

/** GET: sidan. Samma vy som Ordrar, med titeln Administrativt flöde. */
function af_flode_render(FlowStore $store, string $page, ?string $flash, ?string $error): void
{
    if (!af_flode_enabled()) {
        flow_redirect(flow_tab_url(flow_app_home_slug()), 302);
    }
    af_flode_no_live();

        // Ordrar kräver Inköpsmodulen (kunder/flow/ordrar.php anropar flow_purchase_*), etapp 11f.
        // Föranmälan-PDF (kunder/flow/foranmalan_pdf.php) finns bara för kunden som har katalognyckeln foranmalan_pdf.
        if ((string) ($_GET['foranmalan_pdf'] ?? '') === '1' && flow_ext_catalog_has('foranmalan_pdf')) {
            if (!function_exists('flow_foranmalan_pdf_staff_download')) {
                require_once __DIR__ . '/../foranmalan_pdf.php';
            }
            flow_foranmalan_pdf_staff_download((int) ($_GET['id'] ?? 0));
            exit;
        }
        // Alltid nya vyn (v3). Gamla ?v=2/?v=old och sparat sessionsval rensas och landar i v3.
        $ordrarV3 = af_ordrar_v3_mode();
        if (array_key_exists('klart', $_GET)) {
            $q = $_GET;
            unset($q['klart']);
            $q['p'] = 'flode';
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
        $open = $openId > 0 && function_exists('af_ordrar_visible_get') ? af_ordrar_visible_get($openId) : ($openId > 0 ? af_purchase_get($openId) : null);
        if (false && is_array($open) && (string) ($_GET['fortnox_kontroll'] ?? '') === '1'
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            // Bara läsning: Fortnox-orderns rader, summor och ansökan per person.
            flow_json(af_ordrar_fortnox_kontroll($open));
        }
        if (is_array($open)) {
            $company = flow_normalize_company($open['company'] ?? $company) ?? $company;
        }
        $GLOBALS['_FLOW_ORDRAR_V3'] = $ordrarV3 && is_array($open) && $openId > 0 && af_ordrar_v3_supports($open);
        $wantStop = af_ordrar_requested_stop();
        $flowOrdrarStarted = microtime(true);
        if ($openId > 0 && !is_array($open)) {
            $open = function_exists('af_ordrar_visible_get') ? af_ordrar_visible_get($openId) : af_purchase_get($openId);
        }
        if ($openId > 0 && !is_array($open)) {
            $back = af_ordrar_url(['co' => $company] + af_ordrar_context_params($company));
            $body = '<section class="ordrar is-open" data-v3-root data-id="' . $openId . '">'
                . '<a class="v3-back" href="' . e($back) . '">← Tillbaka</a>'
                . '<h1>Ordern hittades inte</h1></section>';
            flow_timing_span('order', microtime(true) - $flowOrdrarStarted);
            flow_layout('Administrativt flöde', 'flode', af_hide_etapp1_html($body));
            return;
        }
        $ordrarRefresh = (string) ($_GET['refresh'] ?? '') === '1';
        // Lantmäteriet av i adminflödet (Jonathan 29/11): ingen kö, inget uppslag, även på Uppdatera.
        if (!$ordrarRefresh && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && function_exists('af_ordrar_external_live')) {
            af_ordrar_external_live(false);
        } elseif ($ordrarRefresh && function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
            af_ordrar_external_live(false);
        }
        if (is_array($open)) {
            $reminder = af_ordrar_reminder_for_row($open, $openId);
            $allowLookup = false;
            $open = af_ordrar_prepare_open_identity($open, is_array($reminder) ? $reminder : null, $allowLookup);
            if ($ordrarRefresh) {
                $open = af_ordrar_persist_postnummer($open, is_array($reminder) ? $reminder : null);
            }
            // P-8: shopnumret som tidigare skrevs här syns vid nästa tick, eller efter en sparande POST.
            if ($ordrarRefresh) {
                $open = af_ordrar_sync_matched_owner($open, $reminder);
                // Hela ägarlistan från uppslaget ersätter automatiska ägare (handskrivna lämnas).
                $open = af_ordrar_sync_lookup_owners($open, is_array($reminder) ? $reminder : null);
            }
        }
        $openKind = is_array($open) ? (af_purchase_normalize_kind($open['kind'] ?? '') ?? '') : '';
        $openSolar = $openKind === 'batteri' || $openKind === 'sol';
        if (false && is_array($open) // etapp 1: ingen automatisk bokning i kopian
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && $wantStop !== 'bekrafta'
            && (string) ($_POST['action'] ?? '') !== 'ordrar.objekt'
            && ($openSolar || trim((string) ($open['fortnox_order'] ?? '')) === '')) {
            try {
                $wasBooked = af_ordrar_is_booked($open);
                $open = af_ordrar_maybe_book_current($store, $open, $error);
                if (!$wasBooked && af_ordrar_is_booked($open)) {
                    $land = 'fakturering';
                    if ($openSolar && !af_ordrar_bestalld($open)) {
                        $land = 'bestall';
                    }
                    flow_redirect(af_ordrar_url([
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
        if (!$ordrarRefresh && function_exists('af_ordrar_external_live')) {
            af_ordrar_external_live(false);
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
                    $posted = af_ordrar_anlaggnings_id_digits($posted);
                } else {
                    $posted = trim($posted);
                }
                if ($posted !== '') {
                    $open[$key] = $posted;
                }
            }
            $postedKundpris = trim((string) ($_POST['kundpris'] ?? ''));
            $postedPrice = (int) round(af_purchase_amount($postedKundpris));
            if ($postedPrice > 0) {
                $open['kundpris'] = $postedPrice;
                unset($open['kundpris_text']);
            } elseif ($postedKundpris !== '') {
                $open['kundpris_text'] = $postedKundpris;
            }
        }
        if ($openId > 0 && !af_ordrar_view_shared()) {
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
        $sharedV3 = $ordrarV3 && af_ordrar_view_shared();
        $sharedAuto = $ordrarV3 && af_ordrar_view() === 'lista' && $openId <= 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && (string) ($_GET['intent'] ?? '') !== 'rows';
        if ($sharedV3 && $openId > 0 && is_array($open) && af_ordrar_v3_supports($open)) {
            // Delad vy: listan till vänster, ordern (v3) till höger. Samma sida, samma formulär och skript.
            $sharedOpen = $open;
            $GLOBALS['_FLOW_ORDRAR_LIST_ONLY'] = true;
            $GLOBALS['_FLOW_ORDRAR_SEL_ID'] = $openId;
            $open = null;
            $listBody = require __DIR__ . '/pages/ordrar.php';
            $open = $sharedOpen;
            $GLOBALS['_FLOW_ORDRAR_V3'] = true;
            $body = af_ordrar_shared_wrap($listBody, require __DIR__ . '/pages/ordrar_v3.php', false);
        } elseif ($sharedAuto) {
            // Inget id: listan ritas, och första öppna raden visas i högerkolumnen (bara läsning, inga uppslag).
            // Mobil och smal skärm döljer den med CSS och visar bara listan.
            $GLOBALS['_FLOW_ORDRAR_LIST_ONLY'] = true;
            $GLOBALS['_FLOW_ORDRAR_SEL_FIRST'] = true;
            $open = null;
            $listBody = require __DIR__ . '/pages/ordrar.php';
            $orderBody = '';
            // Formulärmål och data-self i ordern ska behålla den delade vyn efter en åtgärd.
            $_GET['view'] = 'lista';
            $autoId = (int) ($GLOBALS['_FLOW_ORDRAR_FIRST_ID'] ?? 0);
            // Orderkortet använder samma smala fillista som sidan (flow_bootstrap_light_pages, flode), ingen extra laddning här.
            $autoOpen = $autoId > 0 ? af_ordrar_visible_get($autoId) : null;
            if (is_array($autoOpen) && af_ordrar_v3_supports($autoOpen)) {
                $company = flow_normalize_company($autoOpen['company'] ?? $company) ?? $company;
                $reminder = af_ordrar_reminder_for_row($autoOpen, $autoId);
                // Ren läsning: samma identitet som med id, men inget sparas (GET där ordern inte öppnats).
                $open = af_ordrar_prepare_open_identity($autoOpen, is_array($reminder) ? $reminder : null, false, false);
                $openId = $autoId;
                $flash = null;
                $error = null;
                $GLOBALS['_FLOW_ORDRAR_V3'] = true;
                $orderBody = require __DIR__ . '/pages/ordrar_v3.php';
            }
            $body = af_ordrar_shared_wrap($listBody, $orderBody, true);
        } elseif ($ordrarV3 && is_array($open) && $openId > 0 && af_ordrar_v3_supports($open)) {
            $body = require __DIR__ . '/pages/ordrar_v3.php';
        } else {
            $body = require __DIR__ . '/pages/ordrar.php';
            if ($ordrarV3 && is_array($open) && $openId > 0) {
                $body = af_ordrar_v3_fallback_note($openId, $company) . $body;
            }
        }
        flow_timing_span($openId > 0 ? 'order' : 'ordrar', microtime(true) - $flowOrdrarStarted);
        flow_layout('Administrativt flöde', 'flode', af_hide_etapp1_html($body));
        } finally {
            if (!empty($flowOrdrarYield) && function_exists('flow_session_resume')) {
                flow_session_resume();
            }
        }
        return;
}


/** POST: sparningar och åtgärder för Ordrar-kopian. Samma svar som Ordrar; åtgärder som nås av externa tjänster nekas. */
function af_flode_post(FlowStore $store, string $page, ?string &$flash, ?string &$error): void
{
    if (!af_flode_enabled()) {
        flow_redirect(flow_tab_url(flow_app_home_slug()), 302);
    }
    af_flode_no_live();

    $action = '';
    try {
        flow_merge_json_request();
        flow_require_csrf();
        $action = (string) ($_POST['action'] ?? '');
        flow_bootstrap_load_action_modules($action); flow_ext_flush_modules();
        $flowOfferActions = ['offert.enable', 'offert.test_preview', 'offert.test_send', 'offert.test_send_one', 'offert.backfill_preview', 'offert.backfill_send', 'offert.mall_spara', 'offert.mall_aterstall', 'offert.mall_version', 'offert.mall_fil', 'offert.mall_dolj', 'offert.mall_aterfil'];
        if (in_array($action, $flowOfferActions, true)) {
            flow_utskick_handle_offer_post();
        }
        if ($action === 'reminder.tap') {
            flow_release_session();
        }
        $flash = af_handle_order_action($store, $action);
        if (!in_array($action, ['ordrar.delete', 'ordrar.owner_delete', 'ordrar.natbolag_forslag'], true) && str_starts_with($action, 'ordrar.') && function_exists('af_ordrar_repair_saved')) {
            $repairId = 0;
            $purchaseNow = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
            if (is_array($purchaseNow)) {
                $repairId = (int) ($purchaseNow['reminder_id'] ?? 0);
            }
            if ($repairId <= 0) {
                $repairId = (int) ($_POST['id'] ?? 0);
            }
            try {
                $repaired = af_ordrar_repair_saved($repairId);
                if (is_array($repaired)) {
                    $GLOBALS['_FLOW_LAST_PURCHASE'] = $repaired;
                    $GLOBALS['_FLOW_LAST_ROW'] = $repaired;
                }
            } catch (Throwable) {
            }
        }
        if (flow_wants_json()) {
            if (in_array($action, ['order.fastighet_refresh', 'order.fastighet_undo', 'order.find', 'order.fastighet_suggest', 'order.fastighet_preview', 'order.fastighet_save', 'ordrar.owner_pick_align', 'ordrar.owner_delete', 'ordrar.natbolag_forslag'], true)) {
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
                    && in_array($action, ['order.fastighet_refresh', 'order.fastighet_undo', 'order.fastighet_save', 'ordrar.owner_pick_align'], true)
                    && function_exists('af_order_panels')) {
                    $panelsId = (int) ($payload['order_id'] ?? $_POST['order_id'] ?? $_POST['id'] ?? 0);
                    $panels = $panelsId > 0 && (int) ($payload['written'] ?? 1) > 0 ? af_order_panels($panelsId) : [];
                    if ($panels !== []) {
                        $payload['panels'] = $panels;
                    }
                }
                flow_json(af_hide_etapp1_payload($payload), $status);
            }
            if (str_starts_with($action, 'ordrar.') && function_exists('af_ordrar_external_live')) {
                af_ordrar_external_live(false);
            }
            if ($action === 'inkorg.send_quote' && is_array($GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM'] ?? null)) {
                $ask = $GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM'];
                unset($GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM']);
                flow_json(['ok' => true, 'needs_confirm' => true, 'sent' => false, 'reason' => (string) ($ask['reason'] ?? ''), 'message' => (string) ($ask['message'] ?? '')]);
            }
            $last = $GLOBALS['_FLOW_LAST_ROW'] ?? null;
            $payload = ['ok' => true, 'row' => $last];
            if ($action === 'kontakter.save' || (str_starts_with($action, 'ordrar.') && (string) ($_POST['v3'] ?? '') === '1')) {
                // Kontakter och nya Ordrar visar beskedet som toast.
                $payload['flash'] = $flash;
            }
            if (str_starts_with($action, 'ordrar.') && (string) ($_POST['v3'] ?? '') === '1' && (string) ($_POST['panels'] ?? '') === '1'
                && is_array($last) && function_exists('af_order_panels')) {
                // Klienten ber om uppdaterade rutor (flowOrderChanged) efter en sparning som inte river sidan.
                $panels = af_order_panels((int) ($last['reminder_id'] ?? 0));
                if ($panels !== []) {
                    $payload['panels'] = $panels;
                }
            }
            if ($action === 'ordrar.objekt' && is_array($last)) {
                // N-53: orörda fält fylls från Kontakter (enda källan), aldrig från orderns kopia.
                $payload['contact'] = af_ordrar_objekt_contact_fill($last);
            }
            if ($action === 'ordrar.nasta' && is_array($last)) {
                $payload = array_merge($payload, af_ordrar_ajax_nasta_payload($last, $flash));
            } elseif (in_array($action, ['ordrar.spara', 'ordrar.slutfor', 'ordrar.fortnox_utan_bokning'], true) && is_array($last)) {
                $stop = 'bekrafta';
                if ($action === 'ordrar.slutfor' || $action === 'ordrar.fortnox_utan_bokning') {
                    $stop = (af_ordrar_is_booked($last) || af_ordrar_fakturering_done($last) || af_ordrar_order_lokal($last) || trim((string) ($last['fortnox_order'] ?? '')) !== '')
                        ? 'fakturering'
                        : 'bekrafta';
                }
                $payload = array_merge($payload, af_ordrar_ajax_kind_payload($last, $stop, $flash));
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
            } elseif (in_array($action, ['ordrar.boka', 'ordrar.bestall', 'ordrar.bestall_steg', 'ordrar.boka_bestall', 'ordrar.advance', 'ordrar.fullmakt_resend', 'ordrar.fullmakt_ny', 'ordrar.foranmalan_resend', 'ordrar.seom_customer_send', 'ordrar.vad', 'ordrar.fakturering', 'ordrar.payout_retry', 'ordrar.fortnox_uppdatera', 'ordrar.fortnox_ersatt'], true) && is_array($last)) {
                $from = trim((string) ($_POST['from'] ?? ''));
                if ($action === 'ordrar.advance') {
                    $stop = af_ordrar_solar_next_stop($last, $from !== '' ? $from : 'boka');
                } elseif ($action === 'ordrar.fullmakt_resend' || $action === 'ordrar.fullmakt_ny') {
                    $stop = ($from === 'boka_bestall' || $from === 'bestall' || $from === 'eon') ? $from : 'eon';
                } elseif ($action === 'ordrar.foranmalan_resend' || $action === 'ordrar.seom_customer_send') {
                    $stop = 'eon';
                } elseif ($action === 'ordrar.boka_bestall') {
                    if (af_ordrar_wants_advance($_POST) && af_ordrar_is_booked($last) && af_ordrar_bestalld($last)) {
                        $stop = af_ordrar_solar_next_stop($last, 'boka_bestall');
                    } else {
                        $stop = 'boka_bestall';
                    }
                } elseif ($action === 'ordrar.boka') {
                    $stop = af_ordrar_is_solbatteri($last) ? 'bestall' : 'fakturering';
                } elseif ($action === 'ordrar.vad') {
                    $stop = af_ordrar_wants_advance($_POST) ? 'spec' : 'bekrafta';
                } elseif ($action === 'ordrar.payout_retry') {
                    $stop = 'fakturering';
                } elseif ($action === 'ordrar.fakturering' || $action === 'ordrar.fortnox_uppdatera' || $action === 'ordrar.fortnox_ersatt') {
                    $stop = 'fakturering';
                } elseif ($action === 'ordrar.bestall_steg') {
                    $stop = af_ordrar_wants_advance($_POST) && af_ordrar_bestalld($last) ? 'fakturering' : 'bestall';
                } elseif (af_ordrar_is_solbatteri($last) && af_ordrar_bestalld($last)) {
                    $stop = af_ordrar_solar_next_stop($last, 'bestall');
                } else {
                    $stop = 'bestall';
                }
                $payload = array_merge($payload, af_ordrar_ajax_stop_payload($last, $stop, $flash));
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
            if ($action === 'reminder.tag' && !empty($GLOBALS['_FLOW_OPEN_ORDRAR'])) {
                $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
                $rid = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
                $company = is_array($purchase)
                    ? (string) ($purchase['company'] ?? flow_selected_company())
                    : flow_selected_company();
                $payload['next'] = af_ordrar_url([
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
            flow_json(af_hide_etapp1_payload($payload));
        }
        flow_redirect(af_after_action($page, $action, $flash));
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
            flow_log_app_error(flow_log_surface_from_action($action), $error);
        }
        $publicError = function_exists('flow_public_error_text')
            ? flow_public_error_text($e)
            : (($e instanceof InvalidArgumentException || $e instanceof FlowDbBusyException) ? ($e->getMessage() !== '' ? $e->getMessage() : 'Något gick fel.') : 'Något gick fel.');
        if ($action !== 'ordrar.delete' && str_starts_with($action, 'ordrar.') && function_exists('af_ordrar_save_fail_text')) {
            $publicError = af_ordrar_save_fail_text($publicError);
        }
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => $publicError], $code);
        }
        $error = $publicError;
    }
}

function af_after_action(string $page, string $action, string $flash): string
{
    $q = ['flash' => $flash];
    if (str_starts_with($action, 'inkorg.')) {
        $url = flow_inkorg_after_action($action, $flash);

        return flow_quote_sent_with_reminder($url, $action, $flash, (int) ($GLOBALS['_FLOW_QUOTE_REMINDER'] ?? 0));
    }
    if (str_starts_with($action, 'nyhetsbrev.')) {
        require_once __DIR__ . '/../nyhetsbrev.php';

        return flow_nyhetsbrev_redirect($action, $flash);
    }
    if (str_starts_with($action, 'utskick.')) {
        require_once __DIR__ . '/../utskick_actions.php';

        return flow_utskick_redirect($action, $flash);
    }
    if (str_starts_with($action, 'notiser.')) {
        $flik = trim((string) ($_POST['flik'] ?? ''));
        if (!in_array($flik, ['alla', 'notiser', 'offerter'], true)) {
            $flik = 'notiser';
        }
        $q = ['p' => 'utskick', 'flik' => $flik, 'flash' => $flash];
        foreach (['co', 'ch', 'st', 'pr'] as $key) {
            $value = trim((string) ($_POST[$key] ?? ''));
            if ($value !== '') {
                $q[$key] = $value;
            }
        }
        return flow_url('index.php?' . http_build_query($q));
    }
    if ($action === 'purchase.start' || str_starts_with($action, 'ordrar.')) {
        $purchase = $GLOBALS['_FLOW_LAST_PURCHASE'] ?? null;
        $id = is_array($purchase) ? (int) ($purchase['reminder_id'] ?? 0) : (int) ($_POST['id'] ?? 0);
        $company = is_array($purchase)
            ? (string) ($purchase['company'] ?? flow_selected_company())
            : flow_selected_company();
        $kind = is_array($purchase) ? af_ordrar_ui_kind($purchase['kind'] ?? '') : '';
        $solar = is_array($purchase) && af_ordrar_is_solbatteri($purchase);
        $stop = '';
        if ($action === 'ordrar.delete' || $action === 'ordrar.stang') {
            return af_ordrar_url([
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
                af_ordrar_is_booked($purchase)
                || af_ordrar_fakturering_done($purchase)
                || af_ordrar_order_lokal($purchase)
                || trim((string) ($purchase['fortnox_order'] ?? '')) !== ''
            );
            $stop = $bookedOrOrder ? 'fakturering' : 'bekrafta';
        } elseif ($action === 'ordrar.vad') {
            $stop = af_ordrar_wants_advance($_POST) ? 'spec' : 'bekrafta';
        } elseif ($action === 'ordrar.batterisol') {
            $stop = af_ordrar_wants_advance($_POST) ? 'orderrader' : 'spec';
        } elseif ($action === 'ordrar.foranmalan') {
            $stop = af_ordrar_is_utkast_post($_POST) ? 'eon' : 'fakturering';
        } elseif ($action === 'ordrar.foranmalan-status' || $action === 'ordrar.foranmalan_status_live' || $action === 'ordrar.foranmalan_resend' || $action === 'ordrar.plombbrytning') {
            $stop = 'eon';
        } elseif ($action === 'ordrar.faktura_makulera' || $action === 'ordrar.faktura_kreditera') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.orderrader') {
            $stop = af_ordrar_wants_advance($_POST) ? 'bestall' : 'orderrader';
        } elseif ($action === 'ordrar.solkoll') {
            $stop = 'orderrader';
        } elseif ($action === 'ordrar.payout_retry') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.fakturering' || $action === 'ordrar.fortnox_uppdatera' || $action === 'ordrar.fortnox_ersatt') {
            $stop = 'fakturering';
        } elseif ($action === 'ordrar.bestall_steg') {
            $stop = (is_array($purchase) && af_ordrar_wants_advance($_POST) && af_ordrar_bestalld($purchase)) ? 'fakturering' : 'bestall';
        } elseif ($action === 'ordrar.boka_bestall') {
            if (!$solar || !is_array($purchase) || !af_ordrar_wants_advance($_POST) || !af_ordrar_is_booked($purchase) || !af_ordrar_bestalld($purchase)) {
                $stop = 'boka_bestall';
            } else {
                $stop = af_ordrar_solar_next_stop($purchase, 'boka_bestall');
            }
        } elseif ($action === 'ordrar.bestall') {
            if (!$solar || !is_array($purchase) || !af_ordrar_bestalld($purchase)) {
                $stop = 'bestall';
            } else {
                $stop = af_ordrar_solar_next_stop($purchase, 'bestall');
            }
        } elseif ($action === 'ordrar.seom_customer_send') {
            $stop = 'eon';
        } elseif ($action === 'ordrar.fullmakt_resend' || $action === 'ordrar.fullmakt_ny') {
            $from = trim((string) ($_POST['from'] ?? ''));
            $stop = ($from === 'boka_bestall' || $from === 'eon') ? $from : 'eon';
        } elseif ($action === 'ordrar.advance') {
            $from = trim((string) ($_POST['from'] ?? ''));
            $stop = is_array($purchase) ? af_ordrar_solar_next_stop($purchase, $from !== '' ? $from : '') : '';
        } elseif ($action === 'ordrar.boka') {
            $stop = $solar ? 'bestall' : 'fakturering';
        } elseif ($action === 'ordrar.fortnox') {
            $stop = 'fakturering';
        }
        $stop = af_ordrar_keep_status_stop($action, $stop);
        $urlExtra = [
            'id' => $id,
            'co' => $company,
            'flash' => $flash !== '' ? $flash : null,
            'stop' => $stop,
        ];
        if ($action === 'ordrar.staff_owner') {
            foreach (af_ordrar_context_params($company) as $key => $value) {
                $urlExtra[$key] = $value;
            }
        }
        return af_ordrar_url($urlExtra);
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
        return af_purchase_url([
            'id' => $id,
            'step' => $step,
            'co' => $company,
            'flash' => $flash !== '' ? $flash : null,
        ]);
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
        return flow_url('index.php?p=flode');
    }
    if ($action === 'sack.send') {
        return flow_url('index.php?' . http_build_query([
            'p' => 'sack',
            'flash' => $flash !== '' ? $flash : null,
        ]));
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
        return af_ordrar_url([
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

/**
 * Ordrar- och order-åtgärder för kopian. Ärenden utanför ordrar./order. och nekade åtgärder ger «Okänd åtgärd.».
 * Samma grenar som Ordrar (kopierade ur index.php flow_handle_action med omdöpta funktioner).
 */
function af_handle_order_action(FlowStore $store, string $action): string
{
    if (!str_starts_with($action, 'ordrar.') && !str_starts_with($action, 'order.') || in_array($action, AF_NEKADE_ATGARDER, true)) {
        throw new InvalidArgumentException('Okänd åtgärd.');
    }
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (function_exists('af_orders_api_enter')) {
        af_orders_api_enter($action);
    }
    af_flode_no_live();
    switch ($action) {
        case 'ordrar.staff_owner':
            $row = af_ordrar_set_staff_owner((int) ($_POST['id'] ?? 0), (string) ($_POST['staff'] ?? $_POST['owner'] ?? ''));
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            return 'Tillhör sparad.';

        case 'ordrar.confirm':
        case 'ordrar.spara':
            $row = af_ordrar_save_questions($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.nasta':
            $row = af_ordrar_save_questions($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.slutfor':
            $row = af_ordrar_slutfor($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return af_ordrar_slutfor_flash($row, $store);

        case 'ordrar.fortnox_utan_bokning':
            $before = af_ordrar_require((int) ($_POST['id'] ?? 0));
            $hadOrder = trim((string) ($before['fortnox_order'] ?? '')) !== '';
            $row = af_ordrar_fortnox_utan_bokning($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
            if ($orderNo === '' && af_ordrar_order_lokal($row) && trim((string) ($row['fortnox_error'] ?? '')) === '') {
                return af_ordrar_fortnox_skip_note();
            }
            if ($hadOrder && $orderNo !== '') {
                return 'Fortnox-order ' . $orderNo . ' finns redan.';
            }
            if ($orderNo !== '') {
                return 'Fortnox-order ' . $orderNo . ' skapad.';
            }
            return 'Fortnox-order skapades inte.';

        case 'ordrar.pick':
            $row = af_ordrar_save_pick($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return '';

        case 'ordrar.laddbox':
            $row = af_ordrar_save_laddbox($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.batterisol':
            $row = af_ordrar_save_batterisol($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (af_ordrar_wants_advance($_POST) && af_ordrar_is_solbatteri($row) && af_ordrar_foranmalan_status($row) === 'A') {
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
            $row = af_ordrar_save_foranmalan($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return af_ordrar_is_utkast_post($_POST) ? 'Sparad.' : 'Föranmälan skickad.';

        case 'ordrar.foranmalan_resend':
            $row = af_ordrar_foranmalan_resend($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Föranmälan skickad igen.';

        case 'ordrar.plombbrytning':
            $row = af_ordrar_plombbrytning_save($_POST);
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
            $row = af_ordrar_save_foranmalan_status($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.foranmalan_status_live':
            $row = af_ordrar_require((int) ($_POST['id'] ?? 0));
            if (!function_exists('flow_agent_api_ordrar_status_read')) {
                throw new InvalidArgumentException('Kunde inte läsa status från AgentApi.');
            }
            $read = flow_agent_api_ordrar_status_read($row);
            if (($read['ok'] ?? false) !== true) {
                throw new InvalidArgumentException('Kunde inte läsa status från AgentApi.');
            }
            $fresh = function_exists('af_purchase_get') ? af_purchase_get((int) ($row['reminder_id'] ?? 0)) : null;
            $row = is_array($fresh) ? $fresh : $row;
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Status uppdaterad.';

        case 'ordrar.faktura_makulera':
            $row = af_ordrar_faktura_makulera($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fakturan är makulerad.';

        case 'ordrar.faktura_kreditera':
            $row = af_ordrar_faktura_kreditera($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Fakturan är krediterad.';

        case 'ordrar.orderrader':
            $row = af_ordrar_save_orderrader($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.install_note':
            $row = af_ordrar_save_install_note($_POST);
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
            $row = af_ordrar_save_vad($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.fakturering':
            try {
                af_ordrar_fakturering_gate($_POST);
            } catch (InvalidArgumentException $e) {
                $row = af_ordrar_require((int) ($_POST['id'] ?? 0));
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                throw $e;
            }
            $row = af_ordrar_save_fakturering($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $created = af_ordrar_fakturering_intent($_POST) === 'faktura';
            if ($created && af_ordrar_payout_any_failed($row)) {
                $detail = af_ordrar_payout_failed_errors($row);
                return 'Faktura skapad. Kreditering misslyckades för minst en utbetalning.' . ($detail !== '' ? ' ' . $detail : '');
            }
            if ($created) {
                return 'Faktura skapad.';
            }
            $changes = trim((string) ($GLOBALS['_FLOW_FAKTURA_CHANGES'] ?? ''));
            unset($GLOBALS['_FLOW_FAKTURA_CHANGES']);
            return $changes !== '' ? 'Sparad. ' . $changes : 'Sparad.';

        case 'ordrar.payout_retry':
            $row = af_ordrar_payout_retry($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return af_ordrar_payout_retry_flash($row, trim((string) ($_POST['payout_id'] ?? '')));

        case 'ordrar.bestall_steg':
            $row = af_ordrar_save_bestall_steg($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $flash = af_ordrar_bestalld($row) && af_ordrar_wants_advance($_POST) ? 'Beställd.' : 'Sparad.';
            return af_ordrar_flash_with_warnings($flash);

        case 'ordrar.boka_bestall':
            $row = af_ordrar_save_boka_bestall($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $status = af_ordrar_bestallning_status($row);
            if ($status === 'B') {
                return 'Sparad.';
            }
            if (af_ordrar_wants_advance($_POST) && af_ordrar_is_booked($row) && af_ordrar_bestalld($row)) {
                return af_ordrar_flash_with_warnings($status === 'A' ? 'Beställd.' : 'Sparad.');
            }
            return 'Sparad.';

        case 'ordrar.bestall':
            $row = af_ordrar_save_bestall($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return af_ordrar_is_utkast_post($_POST) ? 'Sparad.' : 'Beställd.';

        case 'ordrar.stang':
            $row = af_ordrar_stang($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if (array_key_exists('done', $_POST) && (string) $_POST['done'] === '0') {
                return 'Öppen igen.';
            }
            return 'Stängt.';

        case 'ordrar.manual_done':
            $row = af_ordrar_manual_done($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return af_ordrar_manual_done_on($row) ? 'Ordern är klarmarkerad.' : 'Klarmarkeringen är ångrad.';

        case 'ordrar.objekt':
            $row = af_ordrar_save_objekt($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Sparad.';

        case 'ordrar.delete':
            $row = af_ordrar_delete($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Raderad.';

        case 'ordrar.restore':
            $row = af_ordrar_restore($_POST, $store);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Radering ångrad.';

        case 'ordrar.seom_customer_send':
            $row = af_ordrar_require((int) ($_POST['id'] ?? 0));
            $row = flow_seom_fullmakt_send_customer($row);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'SEOM-blankett skickad till kunden.';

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
            $row = af_ordrar_require((int) ($_POST['id'] ?? 0));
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
            $row = af_ordrar_require((int) ($_POST['id'] ?? 0));
            $from = trim((string) ($_POST['from'] ?? ''));
            if ($from === 'eon') {
                $row = af_ordrar_foranmalan_nasta($store, $row);
            } elseif ($from === 'fardiganmal' || $from === 'fakturera') {
                $row = af_ordrar_stamp_today($row, 'fardiganmald');
                $row['updated_at'] = flow_now();
                $row = af_purchase_put($row);
            }
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            if ($from === 'eon') {
                if (af_ordrar_foranmalan_alp($row)) {
                    return 'Sparad. ALP-blanketten skickas till kunden med knappen i föranmälan.';
                }
                if (function_exists('flow_ellevio_fullmakt_applies') && flow_ellevio_fullmakt_applies($row)) {
                    return 'E-signering startad.';
                }
                if (flow_ext_catalog_has('fullmakt_automatik') && function_exists('flow_seom_fullmakt_applies') && flow_seom_fullmakt_applies($row)) {
                    $seomStatus = af_ordrar_foranmalan_status($row);
                    if ($seomStatus === 'B' || $seomStatus === 'C') {
                        return 'Sparad.';
                    }
                    return 'SEOM-blankett skapad. Den mejlas inte automatiskt.';
                }
                return 'Föranmälan skickad.';
            }
            return '';

        case 'ordrar.boka':
            $row = af_ordrar_create_booking($store, $_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_booking_saved_flash('Bokad.');

        case 'ordrar.fortnox_invoice_owners':
            $res = af_ordrar_fortnox_invoice_owners($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $res;
            return !empty($res['applied']) ? 'Fakturan uppdaterad.' : 'Kontrollerad.';

        case 'ordrar.fortnox_retry':
            $row = af_ordrar_fortnox_retry($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $fxNo = trim((string) ($row['fortnox_order'] ?? ''));
            return $fxNo !== '' ? 'Fortnox-order ' . $fxNo . ' skapad.' : 'Fortnox-order skapades inte.';

        case 'ordrar.fortnox_uppdatera':
            $res = af_ordrar_fortnox_uppdatera($_POST);
            if (is_array($res['row'] ?? null)) {
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $res['row'];
                $GLOBALS['_FLOW_LAST_ROW'] = $res['row'];
            }
            if (empty($res['ok'])) {
                throw new InvalidArgumentException((string) ($res['message'] ?? 'Fortnox-ordern kunde inte uppdateras.'));
            }
            return (string) $res['message'];

        case 'ordrar.fortnox_ersatt':
            $res = af_ordrar_fortnox_ersatt($_POST);
            if (is_array($res['row'] ?? null)) {
                $GLOBALS['_FLOW_LAST_PURCHASE'] = $res['row'];
                $GLOBALS['_FLOW_LAST_ROW'] = $res['row'];
            }
            if (empty($res['ok'])) {
                throw new InvalidArgumentException((string) ($res['message'] ?? 'Fortnox-ordern kunde inte ersättas.'));
            }
            return (string) $res['message'];

        case 'ordrar.fortnox':
            $row = af_ordrar_create_fortnox($_POST);
            $GLOBALS['_FLOW_LAST_PURCHASE'] = $row;
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            $fxNo = trim((string) ($row['fortnox_order'] ?? ''));
            return $fxNo !== '' ? 'Fortnox-order ' . $fxNo . ' skapad.' : 'Fortnox-order skapades inte.';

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

        case 'order.fastighet_save':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_order_fastighet_save')
                ? flow_order_fastighet_save($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'ordrar.owner_pick_align':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_owner_pick_align_run')
                ? flow_owner_pick_align_run($store, $_POST)
                : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
            return '';

        case 'ordrar.natbolag_forslag':
            $GLOBALS['_FLOW_FASTIGHET_PAYLOAD'] = function_exists('flow_netowner_suggest_run')
                ? flow_netowner_suggest_run($_POST)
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

/**
 * Döljer integrationerna (etapp 1) i kopians html: föranmälan, Solkoll, Fortnox-läsningen, fullmakt och Lantmäteriets
 * fastighetsruta. Filtret tar bort elementen ur sidans markering och lämnar resten orört. Markeringen är den som
 * Ordrar-vyn skriver (data-step, data-nav, data-sub, data-js, id och klasser). Ny markering i de stegen döljs inte av sig själv.
 */
function af_hide_etapp1_html(string $html): string
{
    if (trim($html) === '' || !str_contains($html, '<')) {
        return $html;
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $xp = new DOMXPath($doc);
    $dolda = [
        '//*[@data-step="foranmalan"]', '//*[@data-nav="foranmalan"]', '//*[@id="steg-foranmalan"]', '//*[@id="v3-f-foranmalan"]',
        '//*[contains(concat(" ", normalize-space(@class), " "), " ordrar-foranmalan ")]',
        '//*[@data-sub="solkoll"]', '//*[starts-with(@data-js, "ordrar-solkoll")]', '//*[@id="v3-f-solkoll"]',
        '//*[@data-sub="fx_ro"]', '//*[@id="v3-f-fullmakt"]', '//*[contains(concat(" ", normalize-space(@class), " "), " v3-fullmakt ")]',
        '//*[contains(concat(" ", normalize-space(@class), " "), " ordrar-fastighet ")]',
    ];
    foreach ($dolda as $fraga) {
        foreach ($xp->query($fraga) ?: [] as $nod) {
            $nod->parentNode?->removeChild($nod);
        }
    }
    $body = $doc->getElementsByTagName('body')->item(0);
    $ut = '';
    if ($body instanceof DOMNode) {
        foreach ($body->childNodes as $barn) {
            $ut .= $doc->saveHTML($barn);
        }
    }

    return $ut;
}

/** Filtrerar alla html-strängar i ett JSON-svar (rekursivt) med af_hide_etapp1_html. Andra värden lämnas orörda. */
function af_hide_etapp1_payload(mixed $v): mixed
{
    if (is_string($v)) {
        return af_hide_etapp1_html($v);
    }
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            $v[$k] = af_hide_etapp1_payload($x);
        }
    }

    return $v;
}

