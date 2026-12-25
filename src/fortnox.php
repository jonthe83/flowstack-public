<?php

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/idnr.php';
require_once __DIR__ . '/fortnox_tokens.php';
$flowFortnoxLogger = (defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__)) . '/rot/logger.php';
if (is_file($flowFortnoxLogger)) {
    require_once $flowFortnoxLogger;
}
if (!function_exists('appLog')) {
    /**
     * Fellogg för Fortnox-fel. Rutin-anropet fortnox_request skrivs inte:
     * det är ett spår per anrop, inte ett fel. Texten maskeras (personnummer,
     * kontonummer, mejl, telefon) innan den hamnar i app-errors.jsonl.
     */
    function appLog(string $event, array $context = []): void
    {
        if ($event === 'fortnox_request' || !function_exists('flow_log_app_error')) {
            return;
        }
        $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $message = $event;
        if (is_string($encoded) && $encoded !== '' && $encoded !== '[]') {
            $message .= ' ' . $encoded;
        }
        $message = flow_fortnox_mask_log_text($message);
        flow_log_app_error('fortnox', $message);
    }
}

require_once __DIR__ . '/fortnox/logg_testlead.php'; // uppdelning
require_once __DIR__ . '/fortnox/leveransdatum_artikel.php'; // uppdelning
require_once __DIR__ . '/fortnox/fel_undantag.php'; // uppdelning
require_once __DIR__ . '/fortnox/oauth_refresh.php'; // uppdelning
require_once __DIR__ . '/fortnox_app_oauth.php'; // gemensamma Fortnox-appen (vilande utan nyckel)
require_once __DIR__ . '/fortnox/TransportToken.php'; // uppdelning
require_once __DIR__ . '/fortnox/Artiklar.php'; // uppdelning
require_once __DIR__ . '/fortnox/Kunder.php'; // uppdelning
require_once __DIR__ . '/fortnox/Adress.php'; // uppdelning
require_once __DIR__ . '/fortnox/Skattereduktion.php'; // uppdelning
require_once __DIR__ . '/fortnox/KundOrder.php'; // uppdelning
require_once __DIR__ . '/fortnox/KopOrder.php'; // uppdelning
require_once __DIR__ . '/fortnox/GronTeknikBelopp.php'; // uppdelning
require_once __DIR__ . '/fortnox/GronTeknikTyper.php'; // uppdelning
require_once __DIR__ . '/fortnox/SkattereduktionSkapa.php'; // uppdelning
require_once __DIR__ . '/fortnox/SkattereduktionHydrera.php'; // uppdelning
require_once __DIR__ . '/fortnox/SkattereduktionFel.php'; // uppdelning
require_once __DIR__ . '/fortnox/GronTeknikSkriv.php'; // uppdelning
require_once __DIR__ . '/fortnox/SkattereduktionRensa.php'; // uppdelning
require_once __DIR__ . '/fortnox/GronTeknikNy.php'; // uppdelning
require_once __DIR__ . '/fortnox/OrdrarFakturor.php'; // uppdelning
require_once __DIR__ . '/fortnox/FakturaSkatt.php'; // uppdelning
require_once __DIR__ . '/fortnox/KunderListor.php'; // uppdelning
require_once __DIR__ . '/fortnox/KundGenerell.php'; // gemensamma Fortnox-appen: skapa/hitta kund från kontakt
require_once __DIR__ . '/fortnox/OrderGenerell.php'; // gemensamma Fortnox-appen: tom order för kontaktens kund
require_once __DIR__ . '/fortnox/FortnoxAPI.php'; // uppdelning
require_once __DIR__ . '/fortnox/kund_summor.php'; // uppdelning
