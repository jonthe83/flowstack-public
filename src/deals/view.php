<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Delade vyfunktioner för Affärer: flikremsan Affärer | Påminnelser (ritas på båda sidorna för kund med Sälj & drift)
 * och adressbygget. Ligger här, inte i src/pages/affarer.php, eftersom sidfilen körs med require vid varje rendering.
 */

/** Flikremsan Ärenden | Affärer | Påminnelser. Bakåtkompatibelt: utan ärende-antal visas den ändå. */
function flow_salj_tabs_html(string $on, int $dealCount = 0): string
{
    $caseCount = 0;
    try {
        if (function_exists('flow_case_repo') && function_exists('flow_case_pdo')) {
            $pdo = flow_case_pdo();
            if ($pdo instanceof PDO) {
                $c = flow_case_repo($pdo)->counts('');
                $caseCount = $c['unassigned'];
            }
        }
    } catch (Throwable) {
    }

    return flow_salj_tabs_html_v2($on, $caseCount, $dealCount);
}

/** Trefaldig flikremsa med separata räknare. Anropas direkt från Ärenden-sidan. */
function flow_salj_tabs_html_v2(string $on, int $caseCount = 0, int $dealCount = 0): string
{
    $remindersUrl = function_exists('flow_reminders_url') ? flow_reminders_url(['v' => function_exists('flow_reminder_view') ? flow_reminder_view() : 'today']) : flow_url('index.php?p=reminders&v=today');

    return '<nav class="deals-tabs" aria-label="Sälj &amp; drift">'
        . '<a class="deals-tab' . ($on === 'arenden' ? ' is-on' : '') . '" href="' . e(flow_url('index.php?p=arenden')) . '">Ärenden <b>' . $caseCount . '</b></a>'
        . '<a class="deals-tab' . ($on === 'affarer' ? ' is-on' : '') . '" href="' . e(flow_url('index.php?p=affarer')) . '">Affärer <b>' . $dealCount . '</b></a>'
        . '<a class="deals-tab' . ($on === 'paminnelser' ? ' is-on' : '') . '" href="' . e($remindersUrl) . '">Påminnelser</a>'
        . '</nav>';
}

function flow_deals_page_url(array $q): string
{
    return flow_url('index.php?' . http_build_query(['p' => 'affarer'] + array_filter($q, static fn ($v): bool => $v !== null && $v !== '')));
}

/**
 * Flikremsan överst på Påminnelser-sidan, bara för kund med Sälj & drift (annars tom sträng, sidan som förut).
 * Öppna affärer räknas tenant-scopat via domänen; fel ger 0, aldrig ett fel på påminnelsesidan.
 */
function flow_deals_reminders_tabs_html(): string
{
    if (!function_exists('flow_deals_enabled') || !flow_deals_enabled()) {
        return '';
    }
    try {
        $pdo = flow_deal_pdo();
        $n = $pdo instanceof PDO ? flow_deal_counts($pdo, '')['open'] : 0;
    } catch (Throwable) {
        $n = 0;
    }

    return flow_salj_tabs_html('paminnelser', $n);
}
