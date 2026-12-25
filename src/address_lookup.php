<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/idnr.php';
require_once __DIR__ . '/lm_paid.php';
require_once __DIR__ . '/kontakter_set_region.php';
/**
 * NEW — internapp include. Do not replace live rot/index.php.
 *
 * Live Order search is LantmaterietAPI in rot/data_scraping.php on the
 * server (same class rot/action_page.php uses). The file is not in git.
 * This include moved from rot/ to src/ on 2026-09-23, so the class is
 * looked up in rot/ first (see flow_rot_data_scraping_candidates()).
 * Betald sökning går bara genom src/lm_paid.php (cache, tak, räknare,
 * includeData). Orderns anrop använder src/lm_inskrivning.php med
 * includeData=agareAlla. Förslag och postort använder Referens Uppslag Adress.
 * Do not deploy git rot/index.php over live Order.
 */

require_once __DIR__ . '/address/LookupApi.php';


function flow_rot_kalkyl_address_search(string $address, bool $log = true): ?array
{
    if (function_exists('flow_lm_paid_network_blocked') && flow_lm_paid_network_blocked()) {
        return null;
    }
    if (flow_rot_external_blocked()) {
        return null;
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('rot');
        return null;
    }
    $address = trim($address);
    if ($address === '') {
        return null;
    }
    if (function_exists('flow_pdo_release_if_idle')) {
        flow_pdo_release_if_idle();
    }
    $url = 'https://' . flow_company_calc_domain() . '/rot/action_page.php?address=' . rawurlencode($address);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 15,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: FLOW-Order\r\n",
        ],
    ]);
    $hdrs = [];
    $json = flow_integration_run('lantmateriet', 'kalkyl', $url, function () use ($url, $ctx, &$hdrs) {
        return flow_isolation_http_get($url, false, $ctx, 'lantmateriet', $saw, $hdrs);
    }, false);
    $status = flow_rot_http_status($hdrs);
    if (!$log) {
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : null;
    }
    if (!is_string($json) || $json === '') {
        flow_rot_lookup_log('reservanropet svarade inte', 'HTTP ' . ($status > 0 ? (string) $status : 'saknas'));
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        flow_rot_lookup_log('reservanropet gav inte JSON', 'HTTP ' . ($status > 0 ? (string) $status : 'saknas'));
        return null;
    }
    if ($status >= 400) {
        flow_rot_lookup_log('reservanropet gav fel', 'HTTP ' . (string) $status);
    }
    $err = is_string($data['error'] ?? null) ? trim((string) $data['error']) : '';
    if ($err !== '' && $err !== 'not_found') {
        flow_rot_lookup_log('reservanropet gav fel', $err);
    }
    return $data;
}
