<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundens ledtidsspärr för installationsdag när kalenderbokningen sätts eller flyttas (kunder/flow/install_lead.php).
 * Kunder utan filen har ingen spärr. Kastar den svenska förklaringen. Oförändrad dag ($oldStartsAt) går igenom.
 */
function flow_booking_install_lead_guard(mixed $job, string $startsAt, ?string $oldStartsAt): void
{
    flow_ext_require('install_lead.php');
    if (function_exists('flow_install_lead_calendar_assert')) {
        flow_install_lead_calendar_assert($job, $startsAt, $oldStartsAt);
    }
}

/**
 * Kalenderns sida och åtgärder. Auth och behörighet stannar här.
 * Reglerna anropas, de skrivs inte om.
 */
function flow_booking_http_action(FlowStore $store, string $action): string
{
    switch ($action) {
        case 'booking.create':
            $postedCompany = flow_normalize_company($_POST['company'] ?? null);
            if ($postedCompany !== null && function_exists('flow_company_allowed') && !flow_company_allowed($postedCompany)) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            $posted = $_POST;
            $posted['keep_posted_assignees'] = '1';
            flow_booking_install_lead_guard($posted['job_types'] ?? ($posted['job_type'] ?? null), (string) ($posted['starts_at'] ?? ''), null);
            if (flow_series_wants($posted)) {
                // Återkommande bokning (kö punkt 8): bara en regel i booking_series. Ingen väg till mejl, SMS, webhook eller Outlook.
                $row = flow_series_create($store, $posted);
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                return flow_series_flash('Serien är bokad.');
            }
            $row = flow_create_booking(
                $store,
                (string) ($posted['customer'] ?? ''),
                $posted['assignees'] ?? [],
                (string) ($posted['starts_at'] ?? ''),
                isset($posted['ends_at']) ? (string) $posted['ends_at'] : null,
                $posted['job_types'] ?? ($posted['job_type'] ?? null),
                $posted
            );
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_booking_saved_flash('Bokad.');

        case 'booking.update':
            if ((int) ($_POST['series_id'] ?? 0) > 0) {
                $row = flow_series_update($store, (int) $_POST['series_id'], (string) ($_POST['occ_date'] ?? ''), (string) ($_POST['scope'] ?? ''), [
                    'customer' => (string) ($_POST['customer'] ?? ''),
                    'assignees' => $_POST['assignees'] ?? [],
                    'starts_at' => (string) ($_POST['starts_at'] ?? ''),
                    'ends_at' => (string) ($_POST['ends_at'] ?? ''),
                    'job_type' => $_POST['job_types'] ?? ($_POST['job_type'] ?? []),
                    'email' => $_POST['email'] ?? '',
                    'phone' => $_POST['phone'] ?? '',
                    'address' => $_POST['address'] ?? '',
                    'postal_code' => $_POST['postal_code'] ?? '',
                    'city' => $_POST['city'] ?? '',
                    'notes' => $_POST['notes'] ?? '',
                    'rep_freq' => $_POST['rep_freq'] ?? '',
                    'rep_days' => $_POST['rep_days'] ?? [],
                    'rep_end' => $_POST['rep_end'] ?? '',
                    'rep_count' => $_POST['rep_count'] ?? '',
                    'rep_until' => $_POST['rep_until'] ?? '',
                ]);
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                return flow_series_flash('Uppdaterad.');
            }
            $oldBooking = $store->getBooking((int) ($_POST['id'] ?? 0));
            $postedJob = $_POST['job_types'] ?? ($_POST['job_type'] ?? []);
            flow_booking_install_lead_guard(
                $postedJob === [] || $postedJob === '' ? (is_array($oldBooking) ? ($oldBooking['job_type'] ?? null) : null) : $postedJob,
                (string) ($_POST['starts_at'] ?? ''),
                is_array($oldBooking) ? (string) ($oldBooking['starts_at'] ?? '') : null
            );
            $row = flow_update_booking($store, (int) ($_POST['id'] ?? 0), [
                'customer' => (string) ($_POST['customer'] ?? ''),
                'assignees' => $_POST['assignees'] ?? [],
                'starts_at' => (string) ($_POST['starts_at'] ?? ''),
                'ends_at' => (string) ($_POST['ends_at'] ?? ''),
                'job_type' => $_POST['job_types'] ?? ($_POST['job_type'] ?? []),
                'email' => $_POST['email'] ?? '',
                'phone' => $_POST['phone'] ?? '',
                'address' => $_POST['address'] ?? '',
                'postal_code' => $_POST['postal_code'] ?? '',
                'city' => $_POST['city'] ?? '',
                'notes' => $_POST['notes'] ?? '',
                'company' => $_POST['company'] ?? null,
                'keep_posted_assignees' => '1',
            ]);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return flow_booking_saved_flash('Uppdaterad.');

        case 'booking.move':
            // Dra och släpp i veckovyn: bara tiden, längden behålls, inget flyttmejl. Bara JSON.
            if (!flow_wants_json()) {
                throw new InvalidArgumentException('Bara JSON.');
            }
            if ((int) ($_POST['series_id'] ?? 0) > 0) {
                $row = flow_series_move($store, (int) $_POST['series_id'], (string) ($_POST['occ_date'] ?? ''), (string) ($_POST['scope'] ?? ''), (string) ($_POST['starts_at'] ?? ''), (string) ($_POST['ends_at'] ?? ''));
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                flow_json(['ok' => true, 'series' => true, 'flash' => '', 'starts_at' => (string) ($row['starts_at'] ?? ''), 'ends_at' => (string) ($row['ends_at'] ?? '')]);
            }
            $oldBooking = $store->getBooking((int) ($_POST['id'] ?? 0));
            flow_booking_install_lead_guard(
                is_array($oldBooking) ? ($oldBooking['job_type'] ?? null) : null,
                (string) ($_POST['starts_at'] ?? ''),
                is_array($oldBooking) ? (string) ($oldBooking['starts_at'] ?? '') : null
            );
            $row = flow_booking_move($store, (int) ($_POST['id'] ?? 0), (string) ($_POST['starts_at'] ?? ''), (string) ($_POST['ends_at'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            flow_json([
                'ok' => true,
                'flash' => trim(flow_booking_saved_flash('')), // tom när inget att varna om (krock, Outlook)
                'starts_at' => (string) ($row['starts_at'] ?? ''),
                'ends_at' => (string) ($row['ends_at'] ?? ''),
            ]);

        case 'booking.buffer':
            // Buffert mellan bokningar med adress (bara kund, tenant ≥ 2). En rad i kundens inställningar.
            if (!flow_wants_json() || !flow_copy_core()) {
                throw new InvalidArgumentException('Finns inte.');
            }
            require_once dirname(__DIR__) . '/calendar/smart.php';
            flow_json(['ok' => true, 'buffer' => flow_calendar_buffer_save($_POST['buffer'] ?? null)]);

        case 'booking.external':
            // Växlarna för den inloggades egen externa kalender (bara kund, tenant ≥ 2).
            if (!flow_wants_json() || !flow_copy_core()) {
                throw new InvalidArgumentException('Finns inte.');
            }
            require_once dirname(__DIR__) . '/mail_calendar/Own.php';
            flow_mail_calendar_own_save($store, $_POST['what'] ?? null, ($_POST['on'] ?? '') === '1');
            flow_json(['ok' => true]);

        case 'booking.contact_by_email':
            // Uppslag för bokningsformuläret: POST med inloggning och CSRF (index.php). Bara samma kund. Skriver inget (#1120).
            if (!flow_wants_json()) {
                throw new InvalidArgumentException('Bara JSON.');
            }
            $hit = flow_booking_contact_by_email((string) ($_POST['email'] ?? ''));
            flow_json(['ok' => true, 'contact' => $hit]);

        case 'booking.cancel':
            if ((int) ($_POST['series_id'] ?? 0) > 0) {
                $row = flow_series_cancel($store, (int) $_POST['series_id'], (string) ($_POST['occ_date'] ?? ''), (string) ($_POST['scope'] ?? ''));
                $GLOBALS['_FLOW_LAST_ROW'] = $row;
                return 'Avbokad.';
            }
            $row = flow_cancel_booking($store, (int) ($_POST['id'] ?? 0));
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Avbokad.';

        case 'calendar_log.cleanup':
            // Engångsstädning av veckologgen (QA/test-rader). Bara JSON, bara
            // admin (Sam L:s egen inloggning eller agenter@flowstack.example.test). Kopia först.
            if (!flow_wants_json()) {
                throw new InvalidArgumentException('Bara JSON.');
            }
            if (!function_exists('flow_is_admin') || !flow_is_admin()) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            $rawIds = $_POST['ids'] ?? [];
            if (is_string($rawIds)) {
                $rawIds = preg_split('/[\s,]+/', $rawIds) ?: [];
            }
            $ids = array_values(array_filter(array_map('intval', is_array($rawIds) ? $rawIds : []), static fn(int $id): bool => $id > 0));
            $dry = !empty($_POST['dry']);
            $GLOBALS['_FLOW_LAST_ROW'] = flow_calendar_log_cleanup($store, $ids, $dry);
            return $dry ? 'Kandidater.' : 'Städad.';

        case 'booking.delete_silent':
            // Tyst borttagning av EN testbokning: bara JSON, bara admin
            // (Sam L:s egen inloggning eller agenter@flowstack.example.test), namnet måste skrivas in. Kopia först; inget
            // mejl/sms/webhook. dry=1 räknar bara och lämnar inga personuppgifter.
            if (!flow_wants_json()) {
                throw new InvalidArgumentException('Bara JSON.');
            }
            if (!function_exists('flow_is_admin') || !flow_is_admin()) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_booking_delete_silent(
                $store,
                (int) ($_POST['id'] ?? 0),
                (string) ($_POST['confirm_name'] ?? ''),
                !empty($_POST['dry'])
            );
            return !empty($_POST['dry']) ? 'Kandidat.' : 'Borttagen.';

        case 'booking.remind':
            $booking = flow_get_booking($store, (int) ($_POST['id'] ?? 0));
            if (!$booking) {
                throw new InvalidArgumentException('Bokningen finns inte.');
            }
            $row = flow_reminder_from_booking($store, $booking);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;
            return 'Påminnelse skapad.';
        default:
            throw new InvalidArgumentException('Okänd bokningsåtgärd.');
    }
}

function flow_booking_http_page(FlowStore $store, ?string $flash, ?string $error): void
{
        $intent = (string) ($_GET['intent'] ?? '');
        // Bolag, filter och CSRF skrivs först. Logg, våg och HTML håller inte låset.
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'
            && function_exists('flow_release_session')
            && session_status() === PHP_SESSION_ACTIVE) {
            if (function_exists('flow_selected_company')) {
                flow_selected_company();
            }
            if (function_exists('flow_booking_who_filter')) {
                flow_booking_who_filter();
            }
            if (function_exists('flow_booking_job_filter')) {
                flow_booking_job_filter();
            }
            if (function_exists('flow_csrf_session_token')) {
                flow_csrf_session_token();
            }
            if (function_exists('flow_csrf_token')) {
                flow_csrf_token();
            }
            flow_release_session();
        }
        if ($intent === 'reminder-names') {
            $company = flow_normalize_company($_GET['co'] ?? null) ?? flow_selected_company();
            flow_json([
                'ok' => true,
                'hits' => flow_search_reminder_names($store, (string) ($_GET['q'] ?? ''), $company),
            ]);
        }
        if ($intent === 'calendar-match-debug') {
            if (!flow_calendar_match_debug_allowed()) {
                flow_json(['ok' => false, 'error' => 'Inte behörig.'], 403);
            }
            try {
                flow_json(flow_calendar_match_debug(
                    $store,
                    (string) ($_GET['date'] ?? ''),
                    (string) ($_GET['who'] ?? '')
                ));
            } catch (InvalidArgumentException $e) {
                if (function_exists('flow_log_uncaught')) {
                    flow_log_uncaught('calendar-match-debug', $e);
                }
                $public = function_exists('flow_public_error_text') ? flow_public_error_text($e) : 'Något gick fel.';
                flow_json(['ok' => false, 'error' => $public], 400);
            }
        }
        if ($intent === 'calendar-search') {
            flow_calendar_respond_search($store);
        }
        if ($intent === 'calendar-occupancy') {
            flow_calendar_respond_occupancy($store);
        }
        if (in_array($intent, ['calendar-find', 'calendar-quick', 'calendar-prep'], true)) {
            flow_calendar_respond_smart($store, $intent);
        }
        if ($intent === 'calendar-list') {
            flow_calendar_respond_list($store);
        }
        if ($intent === 'calendar-log') {
            $flowLogStarted = microtime(true);
            $win = flow_calendar_visible_window();
            $lines = [];
            try {
                foreach (flow_calendar_log_for_week($win['monday'], 100, $store, flow_selected_company()) as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $line = flow_calendar_log_line($entry);
                    if ($line !== '') {
                        $lines[] = $line;
                    }
                }
            } catch (Throwable $e) {
                error_log('calendar week log ' . $e::class);
            }
            flow_timing_span('calendar_log', microtime(true) - $flowLogStarted);
            flow_json(['ok' => true, 'lines' => $lines]);
        }
        $openBooking = flow_bookings_apply_open($store);
        if ($intent === 'calendar-bookings' || $intent === 'calendar-outlook') {
            flow_calendar_respond_wave($store, $intent);
        }
        $flowCalStarted = microtime(true);
        $fromReminderId = (int) ($_GET['from_reminder'] ?? 0);
        $fromReminder = null;
        if ($fromReminderId > 0) {
            $fromRow = flow_get_reminder($store, $fromReminderId);
            if (is_array($fromRow)) {
                $fromReminder = flow_reminder_booking_hit($fromRow);
            }
        }
        // Boka från Att göra: ?kontakt=<id> ger samma seed som from_reminder. Främmande tenant eller bolag ger inget seed. GET skriver inget.
        if ($fromReminder === null) {
            $fromReminder = flow_booking_kontakt_seed((string) ($_GET['kontakt'] ?? ''));
        }
        $win = flow_calendar_visible_window();
        $weekOffset = (int) $win['weekOffset'];
        $monday = $win['monday'];
        $monthView = (bool) $win['monthView'];
        $bookings = [];
        $selectedInstallers = flow_default_sheet_assignees();
        $selectedDay = isset($_GET['d']) ? (int) $_GET['d'] : -1;
        // Full HTML only. JSON intents have already returned. The seed is this user, company and window.
        $flowCalendarInline = true;
        $body = require dirname(__DIR__) . '/pages/bookings.php';
        flow_timing_span('calendar', microtime(true) - $flowCalStarted);
        flow_layout('Kalender · FLOW', 'bookings', $body);
        return;
}
