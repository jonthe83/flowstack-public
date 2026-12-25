<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Busy.php';
require_once __DIR__ . '/Write.php';

/**
 * Den inloggades egen kalender (Kalender våg 2): växlarna i Kalenderns sidopanel. Egen kalender = det kopplade kontot vars adress är
 * inloggningens e-post. Ingen kan slå på, stänga av eller läsa titlar ur någon annans konto härifrån; delade konton sköts av admin
 * under Inställningar. Bara kund > 1, och allt är av tills användaren själv slår på.
 */

/** @return array<string, mixed>|null kontoraden, eller null när ingen egen kalender går att använda */
function flow_mail_calendar_own_account(): ?array
{
    $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
    $pdo = $tenant > 1 ? flow_tenant_config_pdo() : null;
    $email = $pdo instanceof PDO && function_exists('flow_auth_user_email') ? trim((string) flow_auth_user_email()) : '';
    if ($email === '') {
        return null;
    }
    $a = (new FlowMailAccountsRepository($pdo))->findByAddress($tenant, $email);
    if ($a === null || $a['hidden_at'] !== null || $a['status'] !== 'ok' || trim((string) $a['connected_at']) === '' || !in_array($a['provider'], ['m365', 'google'], true)) {
        return null;
    }
    if ($a['provider'] === 'm365') {
        require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';
        if (!flow_m365_connection()['connected']) {
            return null;
        }
    }

    return $a;
}

/**
 * Sparar en växel för den egna kalendern. $what: show (visa mina externa kalendrar) eller write (lägg bokningar i min kalender).
 * Köningen när write slås på och tömningen av titlar när show slås av ligger i set-funktionerna, så admins växlar gör samma sak.
 */
function flow_mail_calendar_own_save(FlowStore $store, mixed $what, bool $on): void
{
    if (!in_array($what, ['show', 'write'], true)) {
        throw new InvalidArgumentException('Okänt val.');
    }
    if (flow_restricted_is_limited()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $a = flow_mail_calendar_own_account();
    if ($a === null) {
        throw new InvalidArgumentException('Din kalender är inte kopplad.');
    }
    $tenant = (int) $a['tenant_id'];
    $id = (string) $a['id'];
    if ($what === 'show') {
        flow_mail_calendar_set_busy($tenant, $id, $on, (string) $a['provider']);

        return;
    }
    flow_mail_calendar_write_set($tenant, $id, $on, (string) $a['provider'], null, $store);
}

/** Sektionen «Min kalender» i sidopanelen. Ett databasfel här får aldrig stoppa kalendersidan. */
function flow_mail_calendar_own_html(): string
{
    try {
        $a = flow_mail_calendar_own_account();
    } catch (PDOException $e) {
        flow_mail_calendar_log('sidopanel', $e::class);

        return '';
    }
    $h = '<section class="cal-sec cal-sec-ext"><h3>Min kalender</h3>';
    if ($a === null) {
        require_once dirname(__DIR__) . '/ikk_ui.php';
        if (flow_ikk_calendar_m365_on() && !flow_mail_calendar_write_shared_app()) {
            return ''; // kundens egen Microsoft-app: kalendern är redan kopplad den vägen
        }
        $admin = function_exists('flow_is_admin') && flow_is_admin();

        return $h . '<p class="cal-ext-note">Koppla din Outlook- eller Google-kalender för att se allt på ett ställe. '
            . ($admin ? '<a href="' . e(flow_url('index.php?p=installningar')) . '#integ-m365">Koppla under Inställningar</a>' : 'Be er administratör koppla din e-postadress.')
            . '</p></section>';
    }
    $off = flow_restricted_is_limited() ? ' disabled' : '';
    $row = static fn (string $what, bool $on, string $label, string $hint): string => '<label class="cal-ext-row"><span class="cal-ext-text"><span class="cal-ext-label">' . e($label) . '</span><span class="cal-ext-hint" id="cal-ext-' . $what . '">' . e($hint) . '</span></span>'
        . '<input class="cal-ext-switch" type="checkbox" role="switch" data-js="cal-ext" value="' . $what . '" aria-label="' . e($label) . '" aria-describedby="cal-ext-' . $what . '"' . ($on ? ' checked' : '') . $off . '></label>';

    return $h . '<p class="cal-ext-account">' . ($a['provider'] === 'm365' ? 'Microsoft 365' : 'Google') . ' · ' . e((string) $a['address']) . '</p>'
        . $row('show', (int) $a['feat_calendar'] === 1, 'Visa mina externa kalendrar', 'Du ser titel och tid. Kollegor ser bara Upptaget. Stänger du av syns du inte heller som upptagen för kollegor eller i Hitta tid.')
        . $row('write', flow_mail_calendar_write_on((int) $a['tenant_id'], (string) $a['id']), 'Lägg bokningar i min kalender', 'Dina kommande bokningar läggs in efter hand, återkommande 60 dagar framåt. Inga inbjudningar skickas.')
        . '<p class="cal-ext-note" data-js="cal-ext-note" role="status">Stänger du av ligger redan inlagda bokningar kvar i din kalender.</p></section>';
}
