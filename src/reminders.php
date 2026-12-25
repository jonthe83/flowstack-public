<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/reminders/ReminderContactAccess.php';
require_once __DIR__ . '/reminders/ReminderNotifier.php';
require_once __DIR__ . '/reminders/ReminderTallyCache.php';
require_once __DIR__ . '/reminders/domain.php';
require_once __DIR__ . '/reminders/api.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/reminders/lista_kontaktprodukt.php'; // uppdelning
require_once __DIR__ . '/reminders/trad_papperskorg.php'; // uppdelning
require_once __DIR__ . '/reminders/taggar_anteckningar.php'; // uppdelning
require_once __DIR__ . '/reminders/adress_ort.php'; // uppdelning

function flow_reminder_ort_cache_put(string $key, string $city, ?int $now = null): void
{
    $cache = flow_reminder_ort_cache_read();
    $cache[$key] = ['c' => trim($city), 't' => $now ?? time()];
    if (count($cache) > 2000) {
        uasort($cache, static fn(array $a, array $b): int => $b['t'] <=> $a['t']);
        $cache = array_slice($cache, 0, 2000, true);
    }
    $GLOBALS['_FLOW_REMINDER_ORT_CACHE'] = $cache;
    // Sidvisning skriver inte. Tick och övriga anrop skriver en nyckel, inte hela dokumentet om SQL är på.
    if (!empty($GLOBALS['_FLOW_PAGE_REQUEST']) && empty($GLOBALS['_FLOW_TICK'])) {
        return;
    }
    if (!flow_private_data_writable()) {
        return;
    }
    if (!function_exists('flow_biz_doc_save')) {
        require_once __DIR__ . '/biz_doc_store.php';
    }
    if (function_exists('flow_biz_doc_use_sql') && flow_biz_doc_use_sql('reminder_ort_cache')) {
        $item = $cache[$key] ?? null;
        $pdo = function_exists('flow_biz_doc_store_pdo') ? flow_biz_doc_store_pdo() : null;
        if (is_array($item) && $pdo instanceof PDO && function_exists('flow_sql_doc_put') && function_exists('flow_biz_doc_store_ensure')) {
            flow_biz_doc_store_ensure($pdo);
            flow_sql_doc_put($pdo, 'ort_' . $key, $item);
        }
    }
    // Utan SQL hålls cachen bara i minnet för den här requesten. Ingen fil skrivs.
}

require_once __DIR__ . '/reminders/ort_budget.php'; // uppdelning
require_once __DIR__ . '/reminders/rubrik_kontakt.php'; // uppdelning
require_once __DIR__ . '/reminders/kontakt_bind.php'; // uppdelning
require_once __DIR__ . '/reminders/anteckning_lank.php'; // uppdelning
require_once __DIR__ . '/reminders/filter_sida.php'; // uppdelning

require_once __DIR__ . '/reminders/prune_backup.php'; // uppdelning
require_once __DIR__ . '/reminders/sync_sql.php'; // uppdelning
require_once __DIR__ . '/reminders/rakna_diag.php'; // uppdelning
require_once __DIR__ . '/reminders/tally_antal.php'; // uppdelning
require_once __DIR__ . '/reminders/vem_sok.php'; // uppdelning
// Säckhämtningen (flow_sack_*) är kundkod: kunder/flow/sack.php, katalognyckeln `sack`.
flow_ext_require('sack.php');
require_once __DIR__ . '/reminders/skapa_indata.php'; // uppdelning
require_once __DIR__ . '/reminders/arende_fall.php'; // uppdelning
require_once __DIR__ . '/reminders/lanka_kontakt.php'; // uppdelning
require_once __DIR__ . '/reminders/skapa_flode.php'; // uppdelning
require_once __DIR__ . '/reminders/hs_lankar.php'; // uppdelning
require_once __DIR__ . '/reminders/skapa_uppdatera.php'; // uppdelning
require_once __DIR__ . '/reminders/status_snooze.php'; // uppdelning
require_once __DIR__ . '/reminders/html_kort.php'; // uppdelning
require_once __DIR__ . '/reminders/rad_sidfiler.php'; // uppdelning
if (!flow_reminders_defer_side_files()) {
    flow_reminders_load_side_files();
}
require_once __DIR__ . '/kontakter_split_city.php';
