<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_stats.php';
require_once __DIR__ . '/dashboard_attgora.php';
require_once __DIR__ . '/mail_accounts/MailAccountsRepository.php';

/**
 * Ny Översikt (p=oversikt) för kärnkund: Börja här, förslag, ett statuskort per app, anslutningar (fas 2, PLAN.md 3.1).
 * Laddas bara av dashboard_route när flow_dashboard_att_gora_on() (tenant ≠ 1, kärnmeny, inte begränsad roll).
 * Bara läsning, inga nätanrop, inga skrivningar. Tenant kommer ur flow_tenant_param() i varje fråga, aldrig ur requesten.
 */

/** Antal poster i «Börja här». */
const DASHBOARD_OVERSIKT_START_MAX = 4;

/**
 * Anslutningar ur tabellen mail_accounts (via FlowMailAccountsRepository, ingen nätkontakt, inga hemligheter, inget DDL).
 * Index: UNIQUE (tenant_id, address) börjar på tenant_id, och en kund har bara en handfull rader.
 * Saknad tabell eller fel ger null (raden utelämnas): vi vet då inte, och påstår inget.
 *
 * @return array{mail:array{n:int,bad:int},cal:array{n:int,bad:int}}|null
 */
function dashboard_oversikt_connections(PDO $pdo): ?array
{
    try {
        $rows = (new FlowMailAccountsRepository($pdo))->listForTenant(flow_tenant_param());
    } catch (Throwable) {
        return null;
    }
    $out = ['mail' => ['n' => 0, 'bad' => 0], 'cal' => ['n' => 0, 'bad' => 0]];
    foreach ($rows as $r) {
        $n = 1;
        $bad = in_array((string) $r['status'], ['login', 'fel'], true) ? 1 : 0;
        foreach ([['mail', 'feat_mail'], ['cal', 'feat_calendar']] as [$k, $col]) {
            if ((int) $r[$col] === 1 && (string) $r['status'] !== 'off') {
                $out[$k]['n'] += $n;
                $out[$k]['bad'] += $bad;
            }
        }
    }

    return $out;
}

/**
 * Alla tal till sidan. Moduler som är av ger ingen nyckel i stats och ingen fråga. Fel ger null, aldrig ett fel i sidan.
 * Frågor: dashboard_collect (en per modul), Att göra-källorna, antal kontakter (COUNT på tenant_id) och anslutningar (en).
 *
 * @return array<string,mixed>
 */
function dashboard_oversikt_collect(?DateTimeImmutable $now = null): array
{
    $on = dashboard_modules_on();
    $meId = function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    $meName = function_exists('flow_reminder_mina_me_name') ? flow_reminder_mina_me_name() : null;
    $stats = dashboard_collect($on, $meId, $meName, $now);
    $groups = ['late' => [], 'today' => [], 'upcoming' => []];
    $more = false;
    try {
        require_once __DIR__ . '/inkorg/paminnelse.php';
        flow_inkorg_pamin_sweep_page(); // som Att göra: förfallna påminnelser öppnar ärendet igen (skickar inget)
        $got = dashboard_attgora_collect($now);
        $groups = $got['groups'];
        $more = $got['more'] !== [];
    } catch (Throwable) {
    }
    $ordered = dashboard_attgora_ordered($groups); // samma lista och ordning som Att göra
    $pdo = dashboard_pdo();
    $contacts = null;
    $conn = null;
    if ($pdo instanceof PDO) {
        // contacts: PRIMARY KEY börjar på tenant_id; en COUNT, ingen radläsning.
        try {
            $contacts = flow_contacts_repo($pdo)->countContacts();
        } catch (Throwable) {
            $contacts = null;
        }
        $conn = dashboard_oversikt_connections($pdo);
    }

    return [
        'on' => $on,
        'stats' => $stats,
        'late' => count($groups['late']),
        'today' => count($groups['today']),
        'more' => $more,
        'total' => count($ordered),
        'start' => array_slice($ordered, 0, DASHBOARD_OVERSIKT_START_MAX),
        'contacts' => $contacts,
        'conn' => $conn,
    ];
}

/** Tal till skärmen: «12+» när Att göra-källorna nått sitt tak (då är det minst så många). */
function dashboard_oversikt_count_label(int $n, bool $more): string
{
    return $n . ($more ? '+' : '');
}

/**
 * Förslag, byggda av regler (ingen språkmodell, inga nätanrop). Fast rangordning, högst tre.
 * Förslagen är bara länkar: de skickar och ändrar ingenting.
 * Hoppade över: dubbelbokning (ingen billig befintlig räkning), mejl «saknas» (kräver läsning av nycklar; bara trasig koppling föreslås).
 *
 * @param array<string,mixed> $data från dashboard_oversikt_collect
 * @return list<array{text:string,href:string,label:string}>
 */
function dashboard_oversikt_suggestions(array $data): array
{
    $stats = (array) ($data['stats'] ?? []);
    $out = [];
    $mine = (int) ($stats['inkorg']['mine'] ?? 0);
    if ($mine > 0) {
        $out[] = ['text' => $mine === 1 ? '1 ärende i Inkorgen är ditt och väntar på svar.' : $mine . ' ärenden i Inkorgen är dina och väntar på svar.', 'href' => flow_tab_url('inkorg'), 'label' => 'Öppna Inkorgen'];
    }
    $old = (int) ($stats['fullmakter']['old'] ?? 0);
    if ($old > 0) {
        $out[] = ['text' => $old === 1 ? '1 dokument har väntat på signering i mer än en vecka.' : $old . ' dokument har väntat på signering i mer än en vecka.', 'href' => flow_url('index.php?p=fullmakter'), 'label' => 'Se dokumenten'];
    }
    $late = (int) ($stats['reminders']['late'] ?? 0);
    if ($late > 0) {
        $out[] = ['text' => $late === 1 ? '1 påminnelse är försenad.' : $late . ' påminnelser är försenade.', 'href' => flow_tab_url('attgora'), 'label' => 'Se vad som är försenat'];
    }
    $bad = (int) ($data['conn']['mail']['bad'] ?? 0);
    if ($bad > 0) {
        $out[] = ['text' => 'Ett mejlkonto har tappat kontakten med Flowstack.', 'href' => flow_url('index.php?p=installningar') . '#integrationer', 'label' => 'Koppla om mejlkonto'];
    }

    return array_slice($out, 0, 3);
}
