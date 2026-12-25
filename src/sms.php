<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/sms_store.php';
require_once __DIR__ . '/tenant_secrets.php';
require_once __DIR__ . '/mail_queue/AttachmentRefs.php';
function flow_suresms_path(): string
{
    return flow_tenant_private_file('suresms/suresms.json', [flow_data_file('suresms.json')]);
}


function flow_sms_sent_path(): string
{
    return flow_data_file('sms-sent.json');
}

/** SQL först (krypterat). Appen skriver aldrig filen. I isolationsläge gäller bara filen, aldrig SQL. */
function flow_suresms_config(): array
{
    $path = flow_suresms_path();
    $sql = function_exists('flow_isolation_active') && flow_isolation_active() ? null : flow_secret_get_or_import('suresms', $path);
    if (is_array($sql)) {
        return $sql;
    }
    if (!is_file($path)) {
        return [];
    }
    $raw = json_decode((string) file_get_contents($path), true);
    return is_array($raw) ? $raw : [];
}


function flow_sms_sent_store(): array
{
    $memo = flow_sms_memo('get');
    if ($memo !== null) {
        return $memo;
    }

    return flow_sms_memo('put', flow_sms_store_load()) ?? [];
}

function flow_sms_save_sent(int $bookingId, array $row): bool
{
    return flow_sms_store_update($bookingId, static function (?array $prev) use ($row): array {
        // SMS får skriva om raden när tiden flyttas. Mejlflaggan ska överleva det,
        // annars skickar nästa tick bekräftelsen en gång till.
        if (is_array($prev) && !empty($prev['email']) && empty($row['email'])) {
            $row['email'] = true;
            if (trim((string) ($row['email_at'] ?? '')) === '') {
                $row['email_at'] = (string) ($prev['email_at'] ?? '');
            }
            if (trim((string) ($row['email_version'] ?? '')) === '') {
                $row['email_version'] = (string) ($prev['email_version'] ?? '');
            }
        }
        // Flyttmejlflaggor ska överleva SMS-omskrivning. Saknas nyckeln
        // i den nya raden återställs den. Uttrycklig false/pending vinner.
        if (is_array($prev) && !array_key_exists('move_email', $row) && !empty($prev['move_email'])) {
            $row['move_email'] = true;
            if (trim((string) ($row['move_email_at'] ?? '')) === '') {
                $row['move_email_at'] = (string) ($prev['move_email_at'] ?? '');
            }
            if (trim((string) ($row['move_starts_at'] ?? '')) === '') {
                $row['move_starts_at'] = (string) ($prev['move_starts_at'] ?? '');
            }
        }
        if (is_array($prev) && !array_key_exists('move_pending', $row) && !empty($prev['move_pending'])) {
            $row['move_pending'] = true;
            if (trim((string) ($row['move_starts_at'] ?? '')) === '') {
                $row['move_starts_at'] = (string) ($prev['move_starts_at'] ?? '');
            }
        }
        foreach (['sms_claim_at', 'sms_claim_starts', 'email_claim_at', 'email_claim_starts'] as $claimKey) {
            if (is_array($prev) && !array_key_exists($claimKey, $row) && array_key_exists($claimKey, $prev)) {
                $row[$claimKey] = $prev[$claimKey];
            }
        }
        if (!empty($row['sms'])) {
            unset($row['sms_claim_at'], $row['sms_claim_starts']);
        }
        if (!empty($row['email'])) {
            unset($row['email_claim_at'], $row['email_claim_starts']);
        }
        return $row;
    });
}

function flow_sms_record_sent(int $bookingId, array $done, array $booking, string $channel): bool
{
    $saved = false;
    for ($try = 0; $try < 3; $try++) {
        if (flow_sms_save_sent($bookingId, $done)) {
            $saved = true;
            break;
        }
    }
    if (!$saved && ($channel === 'sms' || $channel === 'mail')) {
        // Leverantören har redan svarat ok. Anspråket i SQL dör efter 600 s,
        // så filflaggan måste läsas även när PDO finns. Släpp inte anspråket.
        $flagChannel = $channel === 'sms' ? 'sms' : 'email';
        $starts = (string) ($done['starts_at'] ?? '');
        flow_sms_channel_file_mark_sent($bookingId, $flagChannel, $starts);
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', 'sms_sent kunde inte sparas efter utskick');
        }
    }
    if ($channel === 'sms') {
        $type = 'sms';
        $at = trim((string) ($done['sms_at'] ?? ''));
    } elseif ($channel === 'move') {
        $type = 'mail';
        $at = trim((string) ($done['move_email_at'] ?? ''));
    } else {
        $type = 'mail';
        $at = trim((string) ($done['email_at'] ?? ''));
    }
    if ($saved && $at !== '' && function_exists('flow_calendar_log_append')) {
        flow_calendar_log_append($type, $booking, $at);
    }

    return $saved;
}

function flow_sms_sent_row(int $bookingId, string $startsAt): array
{
    $row = flow_sms_sent_store()[(string) $bookingId] ?? [];
    if (!is_array($row) || (string) ($row['starts_at'] ?? '') !== $startsAt) {
        return ['starts_at' => $startsAt, 'sms' => false, 'email' => false];
    }
    return $row;
}

function flow_sms_starts_at_passed(array $row, string $now): bool
{
    $starts = trim((string) ($row['starts_at'] ?? ''));
    return $starts === '' || $starts <= $now;
}

function flow_booking_moment(string $value): ?DateTimeImmutable
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $tz);
    if ($parsed instanceof DateTimeImmutable) {
        return $parsed;
    }
    try {
        return new DateTimeImmutable($value, $tz);
    } catch (Exception) {
        return null;
    }
}

/**
 * Bekräftelsemejl hoppas över bara när starten ligger klart före tickern.
 * starts_at <= now räckte för att en cron som går 16:00 skulle tappa en
 * bokning som börjar 16:00 (samma minut). Femton minuter täcker den
 * minut-träffen och en lite sen cron, utan att mejla ett besök som
 * började för länge sedan.
 *
 * SMS använder fortfarande flow_sms_starts_at_passed. SMS är påminnelsen
 * «kommer imorgon» inom 18 timmar, inte en bekräftelse vid bokningen.
 */
function flow_booking_mail_start_clearly_past(array $row, string $nowSql): bool
{
    $starts = flow_booking_moment((string) ($row['starts_at'] ?? ''));
    $now = flow_booking_moment($nowSql);
    if ($starts === null || $now === null) {
        return true;
    }
    return $starts < $now->modify('-15 minutes');
}

/**
 * @return array{sent: bool, skipped: bool, error: ?string, reason: string}
 */
function flow_sms_provider_delivered(array $result): bool
{
    return !empty($result['ok']) && empty($result['queued']);
}

function flow_booking_channel_result(bool $sent, bool $skipped, ?string $error, string $reason, array $extra = []): array
{
    $out = [
        'sent' => $sent,
        'skipped' => $skipped,
        'error' => $error,
        'reason' => $reason,
    ];
    foreach (['to', 'from', 'path', 'provider'] as $key) {
        if (array_key_exists($key, $extra)) {
            $out[$key] = $extra[$key];
        }
    }
    return $out;
}

/** @param array<string, mixed> $result @return array<string, mixed> */
function flow_booking_move_mail_provider_extra(array $result, string $deliver): array
{
    if ($deliver === '') {
        return [];
    }
    $provider = is_array($result['provider'] ?? null) ? $result['provider'] : [];
    if ($provider === []) {
        $provider = [
            'name' => trim((string) ($result['path'] ?? '')),
            'code' => isset($result['provider_code']) ? (int) $result['provider_code'] : 0,
            'from' => trim((string) ($result['from'] ?? '')),
            'to' => $deliver,
            'id' => trim((string) ($result['id'] ?? '')),
            'ok' => !empty($result['ok']),
        ];
    }
    return [
        'to' => $deliver,
        'from' => trim((string) ($provider['from'] ?? $result['from'] ?? '')),
        'path' => trim((string) ($result['path'] ?? $provider['name'] ?? '')),
        'provider' => $provider,
    ];
}

/** Sant när nyckeln saknas. Avbockad ruta sparar false och släpper mejlen igen. */
function flow_sol_calendar_mail_off(): bool
{
    if (!function_exists('flow_auto_settings')) {
        $rules = flow_ext_template('inkorg_rules');

        return is_callable($rules) && (bool) $rules('sol_calendar_mail_off_default');
    }
    // flow_auto_settings ger alltid nyckeln: sparat värde, annars kundens standard (kundregel sol_calendar_mail_off_default, etapp 11b).
    return !empty(flow_auto_settings()['sol_calendar_mail_off']);
}

function flow_booking_row_is_sol(array $row): bool
{
    $jobs = function_exists('flow_job_types_from_row') ? flow_job_types_from_row($row) : [];
    if (in_array('sol', $jobs, true)) {
        return true;
    }
    $raw = strtolower(trim((string) ($row['job_type'] ?? '')));
    if ($raw !== '' && preg_match('/(?:^|[,;])sol(?:$|[,;])/', $raw) === 1) {
        return true;
    }
    foreach (['product', 'produkt', 'offer'] as $key) {
        $value = strtolower(trim((string) ($row[$key] ?? '')));
        if ($value === '') {
            continue;
        }
        foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
            if (in_array(trim($part), ['sol', 'solceller', 'solpaneler', 'solcell'], true)) {
                return true;
            }
        }
    }
    return false;
}

function flow_sol_calendar_customer_mail_blocked(array $row): bool
{
    return flow_sol_calendar_mail_off() && flow_booking_row_is_sol($row);
}

/**
 * Kundbekräftelse via system_mail (Graph från kontakt@). Inte den inbyggda mail-funktionen.
 *
 * @return array{sent: bool, skipped: bool, error: ?string, reason: string}
 */
/**
 * Bokningens mottagare. Flaggan av lämnar raden. Den målade kopian sparas inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_sms_shown_booking(array $row): array
{
    if (!function_exists('flow_contacts_sole_recipient_apply')) {
        return $row;
    }

    return flow_contacts_sole_recipient_apply($row);
}

function flow_booking_send_customer_mail(array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || ($row['status'] ?? 'booked') === 'cancelled' || flow_sol_calendar_customer_mail_blocked($row)) {
        return flow_booking_channel_result(false, true, null, 'skip');
    }
    $starts = (string) ($row['starts_at'] ?? '');
    $done = flow_sms_sent_row($id, $starts);
    if (function_exists('flow_contacts_strict_booking_unlinked') && flow_contacts_strict_booking_unlinked($row)) {
        return flow_booking_channel_result(false, true, null, 'no-contact');
    }
    $shown = flow_sms_shown_booking($row);
    if (function_exists('flow_contacts_strict_block')) {
        $block = flow_contacts_strict_block($row, 'email');
        if ($block !== '') {
            return flow_booking_channel_result(false, true, $block, 'strict');
        }
    }
    $email = trim((string) ($shown['email'] ?? ''));
    $version = flow_booking_mail_last_changed($row);
    if (flow_sms_email_already_sent($id)) {
        return flow_booking_channel_result(false, false, null, 'already');
    }
    if ($email === '' || !str_contains($email, '@')) {
        return flow_booking_channel_result(false, $email === '', null, $email === '' ? 'no-email' : 'bad-email');
    }
    $job = flow_booking_job_type($shown);
    $subject = match ($job) {
        'laddbox' => flow_email_laddbox_subject($shown),
        'batteri' => flow_email_batteri_subject($shown),
        'sol' => flow_email_sol_subject($shown),
        default => null,
    };
    $text = match ($job) {
        'laddbox' => flow_email_laddbox_text($shown),
        'batteri' => flow_email_batteri_text($shown),
        'sol' => flow_email_sol_text($shown),
        default => flow_email_text($shown),
    };
    $mailCompany = flow_calendar_mail_company($row);
    $mailOpts = [
        'to' => $email,
        'subject' => $subject ?? '',
        'text' => $text,
        'job_type' => $job,
        'tags' => ['kalender'],
        'company' => $mailCompany,
        'guard_template' => 'booking_notice',
        'guard_mode' => 'auto',
        'guard_via' => 'auto',
        'guard_actor' => 'system',
        'booking_id' => $id,
        'starts_at' => $starts,
        'booking_notice_kind' => 'mail',
    ];
    $fromEmail = flow_booking_confirm_mail_from($row);
    if ($fromEmail !== null) {
        $mailOpts['from_email'] = $fromEmail;
        $mailOpts['from_name'] = function_exists('flow_system_mail_from_name')
            ? flow_system_mail_from_name($mailCompany)
            : flow_company_name('branch');
    }
    $mailClaim = flow_sms_channel_claim($id, $starts, 'email');
    if ($mailClaim === 'sent') {
        return flow_booking_channel_result(false, false, null, 'already');
    }
    if ($mailClaim === 'held' || $mailClaim === 'unstored') {
        return flow_booking_channel_result(false, true, 'sms_sent-anspråk', 'claim');
    }
    $noticeId = function_exists('flow_notiser_booking_notice_id') ? flow_notiser_booking_notice_id($row, 'mail') : '';
    $sendMail = static function () use ($mailOpts): array {
        if (!function_exists('flow_booking_ports')) {
            require_once __DIR__ . '/bookings/integrations.php';
        }

        return flow_booking_ports()->sendMail($mailOpts);
    };
    $result = function_exists('flow_notiser_send') && $noticeId !== ''
        ? flow_notiser_send($noticeId, $sendMail)
        : $sendMail();
    if (!empty($result['skipped']) && ($result['reason'] ?? '') === 'notis-av') {
        flow_sms_channel_release($id, 'email', $starts);
        return flow_booking_channel_result(false, true, null, 'notis-av');
    }
    if (empty($result['ok']) || !empty($result['queued'])) {
        if (!empty($result['queued'])) {
            return flow_booking_channel_result(false, true, null, 'queued');
        }
        flow_sms_channel_release($id, 'email', $starts);
        $error = trim((string) ($result['error'] ?? ''));
        if ($error === '') {
            $error = 'Mejlet kunde inte skickas.';
        }
        return flow_booking_channel_result(false, false, $error, 'error');
    }
    $done['email'] = true;
    $done['email_at'] = flow_now();
    $done['email_version'] = $version;
    $done['starts_at'] = $starts;
    $done['created_at'] = (string) ($row['created_at'] ?? '');
    $done['notified_starts_at'] = $starts;
    flow_booking_mail_remember_thread($done, $result, (string) ($subject ?? ''));
    flow_sms_record_sent($id, $done, $row, 'mail');
    return flow_booking_channel_result(true, false, null, 'sent');
}

/**
 * Flyttmejl efter kalenderflytt. Av som standard.
 * $GLOBALS['_FLOW_BOOKING_MOVE_MAIL'] vinner. Annars env BOOKING_MOVE_MAIL.
 * Saknas env läses 0/1 i privat/flags.json. Vitlistan slår inte på flaggan.
 */
function flow_booking_move_mail_enabled(): bool
{
    if (array_key_exists('_FLOW_BOOKING_MOVE_MAIL', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_BOOKING_MOVE_MAIL'];
    }
    $env = getenv('BOOKING_MOVE_MAIL');
    if ($env === false || $env === '') {
        $env = (string) ($_ENV['BOOKING_MOVE_MAIL'] ?? '');
    }
    $env = strtolower(trim((string) $env));
    if ($env !== '') {
        return $env === '1' || $env === 'true' || $env === 'on' || $env === 'yes';
    }

    return flow_booking_move_mail_file_value() === 1;
}

/** 0 eller 1 om flags.json har nyckeln, annars null. Env läses inte här. */
function flow_booking_move_mail_file_value(): ?int
{
    if (!function_exists('flow_flags_file_path')) {
        return null;
    }
    $path = flow_flags_file_path();
    if (!is_string($path) || $path === '' || !is_file($path) || is_link($path)) {
        return null;
    }
    if (function_exists('flow_flags_realpath_inside') && !flow_flags_realpath_inside($path)) {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded) || !array_key_exists('BOOKING_MOVE_MAIL', $decoded)) {
        return null;
    }
    $value = $decoded['BOOKING_MOVE_MAIL'];
    if ($value === 1 || $value === '1' || $value === true) {
        return 1;
    }
    if ($value === 0 || $value === '0' || $value === false) {
        return 0;
    }

    return null;
}

function flow_booking_move_mail_test_deliver_address(): string
{
    return flow_test_recipient(null);
}

function flow_booking_move_mail_test_deliver_ok(mixed $raw): bool
{
    return flow_test_recipient_allowed(trim((string) $raw));
}

/** Bara hookens leveransadress. Tom sträng betyder att mejlet går till bokningen. */
function flow_booking_move_mail_deliver_override(): string
{
    $raw = trim((string) ($GLOBALS['_FLOW_BOOKING_MOVE_MAIL_DELIVER_TO'] ?? ''));
    if (!flow_booking_move_mail_test_deliver_ok($raw)) {
        return '';
    }

    return flow_booking_move_mail_test_deliver_address();
}

/**
 * Testbokningar som får flyttmejl även när flaggan är av.
 * $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_TEST_IDS'] vinner helt, även som tom lista.
 * Annars slås env BOOKING_MOVE_MAIL_TEST_IDS ihop med samma nyckel i privat/flags.json.
 *
 * @return list<int>
 */
function flow_booking_move_mail_test_ids(): array
{
    if (array_key_exists('_FLOW_BOOKING_MOVE_MAIL_TEST_IDS', $GLOBALS)) {
        return flow_booking_move_mail_parse_ids($GLOBALS['_FLOW_BOOKING_MOVE_MAIL_TEST_IDS']);
    }
    $env = getenv('BOOKING_MOVE_MAIL_TEST_IDS');
    if ($env === false || $env === '') {
        $env = (string) ($_ENV['BOOKING_MOVE_MAIL_TEST_IDS'] ?? '');
    }
    $ids = [];
    foreach (array_merge(flow_booking_move_mail_parse_ids($env), flow_booking_move_mail_test_ids_from_flags()) as $id) {
        $ids[$id] = $id;
    }
    $list = array_values($ids);
    sort($list, SORT_NUMERIC);

    return $list;
}

/** @return list<int> */
function flow_booking_move_mail_parse_ids(mixed $raw): array
{
    if (is_int($raw)) {
        return $raw > 0 ? [$raw] : [];
    }
    if (is_string($raw)) {
        $text = trim($raw);
        if ($text === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $text) ?: [] as $part) {
            if (preg_match('/^[1-9]\d*$/', $part) === 1) {
                $ids[(int) $part] = (int) $part;
            }
        }
        $list = array_values($ids);
        sort($list, SORT_NUMERIC);

        return $list;
    }
    if (!is_array($raw)) {
        return [];
    }
    $ids = [];
    foreach ($raw as $item) {
        foreach (flow_booking_move_mail_parse_ids($item) as $id) {
            $ids[$id] = $id;
        }
    }
    $list = array_values($ids);
    sort($list, SORT_NUMERIC);

    return $list;
}

/** @return list<int> */
function flow_booking_move_mail_test_ids_from_flags(): array
{
    if (!function_exists('flow_flags_file_path')) {
        return [];
    }
    $path = flow_flags_file_path();
    if (!is_string($path) || $path === '' || !is_file($path) || is_link($path)) {
        return [];
    }
    if (function_exists('flow_flags_realpath_inside') && !flow_flags_realpath_inside($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded) || !array_key_exists('BOOKING_MOVE_MAIL_TEST_IDS', $decoded)) {
        return [];
    }

    return flow_booking_move_mail_parse_ids($decoded['BOOKING_MOVE_MAIL_TEST_IDS']);
}

function flow_booking_move_mail_test_forced(int $id): bool
{
    $force = $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_TEST_FORCE'] ?? null;

    return $id > 0 && is_int($force) && $force === $id;
}

/**
 * Vitlistad testkund, eller hookens enda testbokning.
 * En riktig kund är aldrig med här. Flaggan för riktiga kunder rörs inte.
 *
 * @param array<string, mixed> $row
 */
function flow_booking_move_mail_for_test(int $id, array $row): bool
{
    if ($id <= 0 || !flow_booking_customer_mail_is_test($row)) {
        return false;
    }
    if (flow_booking_move_mail_test_forced($id)) {
        return true;
    }

    return in_array($id, flow_booking_move_mail_test_ids(), true);
}

/** @param array<string, mixed> $row */
function flow_booking_customer_mail_is_test(array $row): bool
{
    if (!function_exists('flow_test_lead_strict')) {
        return false;
    }
    $shown = function_exists('flow_sms_shown_booking') ? flow_sms_shown_booking($row) : $row;
    $test = flow_test_lead_strict([
        'email' => (string) ($shown['email'] ?? ''),
        'is_test' => !empty($shown['is_test']),
        'flag_reason' => (string) ($shown['flag_reason'] ?? ''),
    ]);
    if (!empty($test['test'])) {
        return true;
    }
    $raw = flow_test_lead_strict([
        'email' => (string) ($row['email'] ?? ''),
        'is_test' => !empty($row['is_test']),
        'flag_reason' => (string) ($row['flag_reason'] ?? ''),
    ]);

    return !empty($raw['test']);
}

/** Senaste tiden kunden redan har fått i bekräftelse eller flyttmejl. */
function flow_booking_move_mail_notified_at(array $done): string
{
    $notified = trim((string) ($done['notified_starts_at'] ?? ''));
    if ($notified !== '') {
        return flow_booking_move_mail_slot($notified);
    }
    if (!empty($done['move_email'])) {
        $moved = trim((string) ($done['move_starts_at'] ?? ''));
        if ($moved !== '') {
            return flow_booking_move_mail_slot($moved);
        }
    }
    if (!empty($done['email']) && empty($done['move_pending'])) {
        return flow_booking_move_mail_slot((string) ($done['starts_at'] ?? ''));
    }

    return '';
}

function flow_booking_move_mail_slot(string $starts): string
{
    $starts = trim($starts);
    $moment = flow_booking_moment($starts);

    return $moment instanceof DateTimeImmutable ? $moment->format('Y-m-d H:i:s') : $starts;
}

function flow_booking_move_mail_now(): string
{
    $frozen = $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_NOW'] ?? null;
    if (is_string($frozen) && trim($frozen) !== '') {
        return flow_booking_move_mail_slot($frozen);
    }

    return flow_booking_move_mail_slot(function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'));
}

/**
 * @param array<string, mixed> $done
 * @param array<string, mixed> $result
 */
function flow_booking_mail_remember_thread(array &$done, array $result, string $subject): void
{
    $subject = trim($subject);
    if ($subject !== '' && trim((string) ($done['email_subject'] ?? '')) === '') {
        $done['email_subject'] = $subject;
    }
    $id = trim((string) ($result['id'] ?? ''));
    $thread = trim((string) ($result['thread_id'] ?? ''));
    if ($thread === '' && $id !== '' && $id !== 'graph') {
        $thread = $id;
    }
    if ($thread !== '' && trim((string) ($done['email_thread_id'] ?? '')) === '') {
        $done['email_thread_id'] = $thread;
    }
    $graph = trim((string) ($result['graph_id'] ?? ''));
    if ($graph !== '' && trim((string) ($done['email_graph_id'] ?? '')) === '') {
        $done['email_graph_id'] = $graph;
    }
}

function flow_booking_move_mail_pdo(): ?PDO
{
    return function_exists('flow_sms_store_pdo') ? flow_sms_store_pdo() : null;
}

function flow_booking_move_mail_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('booking_move_mail_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_sms_repo($pdo)->ensureMoveTables();
    $done[$pdo] = true;
}

function flow_booking_move_mail_queue_put(int $id, string $startsAt): void
{
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO || $id <= 0 || $startsAt === '') {
        return;
    }
    flow_booking_move_mail_ensure($pdo);
    flow_sms_repo($pdo)->queueUpsert($id, $startsAt, flow_booking_move_mail_now());
}

/**
 * Tillbaka till tiden i den skickade bekräftelsen: ta bort kön.
 * Gäller oavsett BOOKING_MOVE_MAIL och vitlista. Sant när posten togs bort.
 */
function flow_booking_move_mail_revert_queue(int $id, string $startsAt): bool
{
    if ($id <= 0 || !flow_sms_email_already_sent($id)) {
        return false;
    }
    $slot = flow_booking_move_mail_slot($startsAt);
    if ($slot === '') {
        return false;
    }
    $prev = flow_sms_sent_store()[(string) $id] ?? [];
    if (!is_array($prev)) {
        $prev = [];
    }
    if (trim((string) ($prev['notified_starts_at'] ?? '')) === '') {
        $prev['notified_starts_at'] = flow_booking_move_mail_notified_at($prev);
    }
    if (flow_booking_move_mail_slot((string) $prev['notified_starts_at']) !== $slot) {
        return false;
    }
    $prev['starts_at'] = $slot;
    $prev['email'] = true;
    $prev['move_pending'] = false;
    $prev['move_starts_at'] = $slot;
    flow_sms_save_sent($id, $prev);
    flow_booking_move_mail_queue_delete($id);

    return true;
}

function flow_booking_move_mail_queue_delete(int $id): void
{
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO || $id <= 0) {
        return;
    }
    flow_booking_move_mail_ensure($pdo);
    flow_sms_repo($pdo)->queueDelete($id);
}

/** @return list<array{booking_id:int,starts_at:string}> */
function flow_booking_move_mail_queue_pending(): array
{
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    flow_booking_move_mail_ensure($pdo);

    return flow_sms_repo($pdo)->queuePending();
}

function flow_booking_move_mail_sent_has(int $id, string $startsAt): bool
{
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO || $id <= 0 || $startsAt === '') {
        return false;
    }
    flow_booking_move_mail_ensure($pdo);

    return flow_sms_repo($pdo)->sentHas($id, $startsAt);
}

/** True när den här körningen fick skriva nyckeln. False när tiden redan är loggad. */
function flow_booking_move_mail_sent_claim(int $id, string $startsAt): bool
{
    if (flow_booking_move_mail_sent_has($id, $startsAt)) {
        return false;
    }
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    flow_booking_move_mail_ensure($pdo);

    return flow_sms_repo($pdo)->sentClaim($id, $startsAt, flow_booking_move_mail_now());
}

function flow_booking_move_mail_sent_release(int $id, string $startsAt): void
{
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO || $id <= 0 || $startsAt === '') {
        return;
    }
    flow_booking_move_mail_ensure($pdo);
    flow_sms_repo($pdo)->sentRelease($id, $startsAt);
}

/**
 * Tid ändrad efter att bekräftelsen gått: skriv en väntande flyttpost.
 * Ny flytt ersätter posten. Sparningen skickar inget mejl.
 * Samma tid som kunden redan fått, eller en avbokning, tar bort kön
 * även när BOOKING_MOVE_MAIL och vitlistan är av.
 *
 * @param array<string, mixed> $booking
 */
function flow_booking_mark_move_mail(int $id, string $startsAt, array $booking = []): void
{
    if ($id <= 0) {
        return;
    }
    if (($booking['status'] ?? 'booked') === 'cancelled') {
        flow_booking_move_mail_queue_delete($id);
        return;
    }
    if (flow_booking_move_mail_revert_queue($id, $startsAt)) {
        return;
    }
    $testPath = $booking !== [] && flow_booking_move_mail_for_test($id, $booking);
    if (!flow_booking_move_mail_enabled() && !$testPath) {
        return;
    }
    if (!flow_sms_email_already_sent($id)) {
        return;
    }
    if ($booking !== [] && flow_booking_customer_mail_is_test($booking) && !$testPath) {
        return;
    }
    if ($booking !== [] && flow_sol_calendar_customer_mail_blocked($booking)) {
        return;
    }
    $prev = flow_sms_sent_store()[(string) $id] ?? [];
    if (!is_array($prev)) {
        $prev = [];
    }
    $slot = flow_booking_move_mail_slot($startsAt);
    if (trim((string) ($prev['notified_starts_at'] ?? '')) === '') {
        $prev['notified_starts_at'] = flow_booking_move_mail_notified_at($prev);
    }
    $prev['starts_at'] = $slot;
    $prev['email'] = true;
    if (flow_booking_move_mail_slot((string) $prev['notified_starts_at']) === $slot) {
        $prev['move_pending'] = false;
        $prev['move_starts_at'] = $slot;
        flow_sms_save_sent($id, $prev);
        flow_booking_move_mail_queue_delete($id);
        return;
    }
    $prev['sms'] = false;
    $prev['move_pending'] = true;
    $prev['move_email'] = false;
    $prev['move_email_at'] = '';
    $prev['move_starts_at'] = $slot;
    flow_sms_save_sent($id, $prev);
    flow_booking_move_mail_queue_put($id, $slot);
}

function flow_email_move_letter(): string
{
    return "{hello}\n\nVi har tyvärr behövt flytta din tid. Den nya tiden är {nar}.\n\nPassar det inte, svara bara på det här mejlet med förslag på senare tider.";
}

/** @param array<string, mixed> $row */
function flow_email_move_text(array $row): string
{
    $letter = flow_email_move_letter();
    if (function_exists('flow_notiser_text') && function_exists('flow_notiser_move_notice_id')) {
        $letter = flow_notiser_text(flow_notiser_move_notice_id($row), $letter);
    }

    return strtr($letter, flow_email_visit_tokens($row));
}

/**
 * Kort kundmejl med den nya tiden. Samma avsändare, ämne och tråd som bekräftelsen.
 * Graph via flow_system_mail_send. Aldrig mail().
 * En gång per sluttid: booking_move_sent har nyckeln booking_id + starts_at.
 *
 * @param array<string, mixed> $row
 * @return array{sent: bool, skipped: bool, error: ?string, reason: string}
 */
function flow_booking_send_move_mail(array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    if (flow_booking_move_mail_test_forced($id) && !flow_booking_customer_mail_is_test($row)) {
        return flow_booking_channel_result(false, true, null, 'skip');
    }
    $testPath = $id > 0 && flow_booking_move_mail_for_test($id, $row);
    if (!flow_booking_move_mail_enabled() && !$testPath) {
        return flow_booking_channel_result(false, true, null, 'skip');
    }
    $starts = flow_booking_move_mail_slot((string) ($row['starts_at'] ?? ''));
    if ($id <= 0 || ($row['status'] ?? 'booked') === 'cancelled' || flow_sol_calendar_customer_mail_blocked($row)) {
        if ($id > 0) {
            flow_booking_move_mail_queue_delete($id);
        }
        return flow_booking_channel_result(false, true, null, 'skip');
    }
    if (flow_booking_customer_mail_is_test($row) && !$testPath) {
        flow_booking_move_mail_queue_delete($id);
        return flow_booking_channel_result(false, true, null, 'skip');
    }
    $done = flow_sms_sent_store()[(string) $id] ?? [];
    if (!is_array($done)) {
        $done = [];
    }
    $notified = flow_booking_move_mail_notified_at($done);
    if ($notified !== '' && $notified === $starts) {
        $done['move_pending'] = false;
        flow_sms_save_sent($id, $done);
        flow_booking_move_mail_queue_delete($id);
        return flow_booking_channel_result(false, true, null, 'same');
    }
    if (empty($done['move_pending'])) {
        $reason = !empty($done['move_email']) ? 'already' : 'skip';
        if ($reason === 'already') {
            flow_booking_move_mail_queue_delete($id);
        }
        return flow_booking_channel_result(false, $reason === 'skip', null, $reason);
    }
    if (flow_booking_move_mail_sent_has($id, $starts)) {
        $done['move_pending'] = false;
        $done['move_email'] = true;
        $done['move_starts_at'] = $starts;
        $done['notified_starts_at'] = $starts;
        flow_sms_save_sent($id, $done);
        flow_booking_move_mail_queue_delete($id);
        return flow_booking_channel_result(false, false, null, 'already');
    }
    if (function_exists('flow_contacts_strict_booking_unlinked') && flow_contacts_strict_booking_unlinked($row)) {
        return flow_booking_channel_result(false, true, null, 'no-contact');
    }
    $shown = flow_sms_shown_booking($row);
    // Samma strikta Kontakter-spärr som bekräftelsemejlet (#777).
    if (function_exists('flow_contacts_strict_block')) {
        $block = flow_contacts_strict_block($row, 'email');
        if ($block !== '') {
            return flow_booking_channel_result(false, true, $block, 'strict');
        }
    }
    $email = trim((string) ($shown['email'] ?? ''));
    if ($email === '' || !str_contains($email, '@')) {
        return flow_booking_channel_result(false, $email === '', null, $email === '' ? 'no-email' : 'bad-email');
    }
    $job = flow_booking_job_type($shown);
    $built = match ($job) {
        'laddbox' => flow_email_laddbox_subject($shown),
        'batteri' => flow_email_batteri_subject($shown),
        'sol' => flow_email_sol_subject($shown),
        default => '',
    };
    $subject = trim((string) ($done['email_subject'] ?? ''));
    if ($subject === '') {
        $subject = $built;
    }
    $mailCompany = flow_calendar_mail_company($row);
    $mailOpts = [
        'to' => $email,
        'subject' => $subject,
        'text' => flow_email_move_text($shown),
        'job_type' => $job,
        'tags' => ['kalender'],
        'company' => $mailCompany,
        'guard_template' => 'booking_notice',
        'guard_mode' => 'auto',
        'guard_via' => 'auto',
        'guard_actor' => 'system',
        'booking_id' => $id,
        'starts_at' => $starts,
        'booking_notice_kind' => 'move',
    ];
    $thread = trim((string) ($done['email_thread_id'] ?? ''));
    if ($thread !== '') {
        $mailOpts['thread_id'] = $thread;
    }
    $graph = trim((string) ($done['email_graph_id'] ?? ''));
    if ($graph !== '') {
        $mailOpts['reply_graph_id'] = $graph;
    }
    $hs = trim((string) ($done['hs_conversation_id'] ?? ''));
    if ($hs !== '') {
        $mailOpts['hs_conversation_id'] = $hs;
    }
    $fromEmail = flow_booking_confirm_mail_from($row);
    if ($fromEmail !== null) {
        $mailOpts['from_email'] = $fromEmail;
        $mailOpts['from_name'] = function_exists('flow_system_mail_from_name')
            ? flow_system_mail_from_name($mailCompany)
            : flow_company_name('branch');
    }
    $deliver = flow_booking_move_mail_test_forced($id) ? flow_booking_move_mail_deliver_override() : '';
    if ($deliver !== '') {
        $mailOpts['deliver_customer_email'] = $email;
        $mailOpts['to'] = $deliver;
        unset($mailOpts['thread_id'], $mailOpts['reply_graph_id'], $mailOpts['hs_conversation_id']);
        if ($mailCompany === 'branch') {
            $mailOpts['deliver_direct'] = 1;
        }
    }
    if (!flow_booking_move_mail_sent_claim($id, $starts)) {
        flow_booking_move_mail_queue_delete($id);
        return flow_booking_channel_result(false, false, null, 'already');
    }
    $noticeId = function_exists('flow_notiser_move_notice_id') ? flow_notiser_move_notice_id($row) : '';
    $sendMail = static function () use ($mailOpts): array {
        if (!function_exists('flow_booking_ports')) {
            require_once __DIR__ . '/bookings/integrations.php';
        }

        return flow_booking_ports()->sendMail($mailOpts);
    };
    $result = function_exists('flow_notiser_send') && $noticeId !== ''
        ? flow_notiser_send($noticeId, $sendMail)
        : $sendMail();
    if (!empty($result['skipped']) && ($result['reason'] ?? '') === 'notis-av') {
        flow_booking_move_mail_sent_release($id, $starts);
        $done['move_pending'] = false;
        flow_sms_save_sent($id, $done);
        flow_booking_move_mail_queue_delete($id);
        return flow_booking_channel_result(false, true, null, 'notis-av');
    }
    if (empty($result['ok']) || !empty($result['queued'])) {
        if (!empty($result['queued'])) {
            return flow_booking_channel_result(false, true, null, 'queued', flow_booking_move_mail_provider_extra($result, $deliver));
        }
        flow_booking_move_mail_sent_release($id, $starts);
        flow_booking_move_mail_queue_put($id, $starts);
        $error = trim((string) ($result['error'] ?? ''));
        if ($error === '') {
            $error = 'Mejlet kunde inte skickas.';
        }
        return flow_booking_channel_result(false, false, $error, 'error', flow_booking_move_mail_provider_extra($result, $deliver));
    }
    $done['move_email'] = true;
    $done['move_email_at'] = flow_now();
    $done['move_pending'] = false;
    $done['move_starts_at'] = $starts;
    $done['starts_at'] = $starts;
    $done['notified_starts_at'] = $starts;
    $done['email'] = true;
    flow_sms_record_sent($id, $done, $row, 'move');
    flow_booking_move_mail_queue_delete($id);
    return flow_booking_channel_result(true, false, null, 'sent', flow_booking_move_mail_provider_extra($result, $deliver));
}

/**
 * Ett köat flyttmejl. Samma steg som sms-cronen tar per post.
 *
 * @return array{sent: bool, skipped: bool, error: ?string, reason: string}
 */
function flow_booking_move_mail_send_queued(FlowStore $store, int $id, ?string $queuedStarts = null): array
{
    $row = $store->getBooking($id);
    if (!is_array($row)) {
        flow_booking_move_mail_queue_delete($id);

        return flow_booking_channel_result(false, true, null, 'skip');
    }
    $slot = flow_booking_move_mail_slot((string) ($row['starts_at'] ?? ''));
    if ($queuedStarts !== null && $slot !== '' && $slot !== flow_booking_move_mail_slot($queuedStarts)) {
        flow_booking_move_mail_queue_put($id, $slot);
    }

    return flow_booking_send_move_mail($row);
}

/**
 * Samma sms-cron som bekräftelserna tar väntande flyttposter.
 * Sluttiden är bokningens tid nu. Samma tid som kunden redan fått hoppas över.
 * Flera flyttar mellan körningarna blir ett mejl.
 * Flaggan av lämnar riktiga kunder i kön. Bara vitlistade testbokningar tas då.
 *
 * @return array{sent:int, skipped:int, errors:list<array{id:int, channel:string, error:string}>}
 */
function flow_booking_move_mail_drain(FlowStore $store): array
{
    $out = ['sent' => 0, 'skipped' => 0, 'errors' => []];
    $enabled = flow_booking_move_mail_enabled();
    $testIds = $enabled ? [] : flow_booking_move_mail_test_ids();
    if (!$enabled && $testIds === []) {
        return $out;
    }
    foreach (flow_booking_move_mail_queue_pending() as $job) {
        $id = (int) $job['booking_id'];
        if (!$enabled && !in_array($id, $testIds, true)) {
            continue;
        }
        if (!$enabled) {
            $row = $store->getBooking($id);
            if (is_array($row) && !flow_booking_move_mail_for_test($id, $row)) {
                continue;
            }
        }
        $result = flow_booking_move_mail_send_queued($store, $id, (string) $job['starts_at']);
        if (!empty($result['sent'])) {
            $out['sent']++;
            continue;
        }
        if (!empty($result['error'])) {
            $out['errors'][] = ['id' => $id, 'channel' => 'email', 'error' => (string) $result['error']];
            continue;
        }
        $out['skipped']++;
    }

    return $out;
}

/**
 * @return array{booking_move_queue:list<array<string, mixed>>, booking_move_sent:list<array<string, mixed>>}
 */
function flow_booking_move_mail_rows_for(int $id): array
{
    $empty = ['booking_move_queue' => [], 'booking_move_sent' => []];
    $pdo = flow_booking_move_mail_pdo();
    if (!$pdo instanceof PDO || $id <= 0) {
        return $empty;
    }
    flow_booking_move_mail_ensure($pdo);

    return flow_sms_repo($pdo)->moveRowsFor($id);
}

function flow_booking_move_mail_test_one_id(array $input): int
{
    if (array_key_exists('ids', $input) || array_key_exists('booking_ids', $input)) {
        return 0;
    }
    $hasBooking = array_key_exists('booking_id', $input);
    $hasId = array_key_exists('id', $input);
    if ($hasBooking && $hasId && (string) $input['booking_id'] !== (string) $input['id']) {
        return 0;
    }
    $raw = $hasBooking ? $input['booking_id'] : ($hasId ? $input['id'] : null);
    if (is_array($raw) || is_float($raw) || is_bool($raw) || $raw === null) {
        return 0;
    }
    if (is_int($raw)) {
        return $raw > 0 ? $raw : 0;
    }
    $text = trim((string) $raw);
    if (preg_match('/^[1-9]\d*$/', $text) !== 1) {
        return 0;
    }

    return (int) $text;
}

/**
 * booking.move_mail_test. Ett boknings-id som måste vara en testbokning.
 * dry saknas eller är 1: inget mejl. dry=0 kräver deliver_to
 * demo.person@example.invalid. Mejlet ritas för testbokningen och
 * skickas dit. send_guard loggar testlead men stoppar inte den här vägen.
 * En bokning som inte är test mejlas aldrig.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_booking_move_mail_test_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'mailed' => false];
    }
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : !array_key_exists('dry', $input);
    $id = flow_booking_move_mail_test_one_id($input);
    if ($id <= 0) {
        return [
            'ok' => false,
            'error' => 'Ett boknings-id.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'mailed' => false,
        ];
    }
    $row = $store->getBooking($id);
    if (!is_array($row)) {
        return [
            'ok' => false,
            'error' => 'Bokningen finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'mailed' => false,
        ];
    }
    $rows = flow_booking_move_mail_rows_for($id);
    if (!flow_booking_customer_mail_is_test($row)) {
        return [
            'ok' => false,
            'error' => 'inte en testbokning',
            'status' => 409,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'mailed' => false,
        ] + $rows;
    }
    $result = null;
    $deliverTo = '';
    if (!$dry) {
        if (!flow_booking_move_mail_test_deliver_ok($input['deliver_to'] ?? null)) {
            return [
                'ok' => false,
                'error' => flow_booking_move_mail_test_deliver_address() === '' ? 'ingen testmottagare finns, inget skickas.' : 'deliver_to ska vara ' . flow_booking_move_mail_test_deliver_address() . '.',
                'status' => 400,
                'dry' => 0,
                'id' => $id,
                'mailed' => false,
            ] + $rows;
        }
        $deliverTo = flow_booking_move_mail_test_deliver_address();
        $queuedStarts = $rows['booking_move_queue'][0]['starts_at'] ?? null;
        $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_TEST_FORCE'] = $id;
        $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_DELIVER_TO'] = $deliverTo;
        $GLOBALS['_FLOW_SEND_GUARD_TESTLEAD_LOG_ONLY'] = true;
        try {
            $result = flow_booking_move_mail_send_queued($store, $id, is_string($queuedStarts) ? $queuedStarts : null);
        } finally {
            unset(
                $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_TEST_FORCE'],
                $GLOBALS['_FLOW_BOOKING_MOVE_MAIL_DELIVER_TO'],
                $GLOBALS['_FLOW_SEND_GUARD_TESTLEAD_LOG_ONLY']
            );
        }
        $rows = flow_booking_move_mail_rows_for($id);
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'deliver_to' => $deliverTo,
        'mailed' => is_array($result) && !empty($result['sent']),
        'result' => $result,
        'status' => 200,
    ] + $rows;
}

function flow_booking_move_test_end(array $row, string $start): string
{
    $oldStart = flow_booking_moment((string) ($row['starts_at'] ?? ''));
    $oldEnd = flow_booking_moment((string) ($row['ends_at'] ?? ''));
    $newStart = flow_booking_moment($start);
    if (!$newStart instanceof DateTimeImmutable) {
        return '';
    }
    $seconds = 3600;
    if ($oldStart instanceof DateTimeImmutable && $oldEnd instanceof DateTimeImmutable) {
        $span = $oldEnd->getTimestamp() - $oldStart->getTimestamp();
        if ($span >= 3600) {
            $seconds = $span;
        }
    }

    return $newStart->modify('+' . $seconds . ' seconds')->format('Y-m-d H:i:s');
}

/**
 * booking.move_test. Flyttar en testboknings tid via flow_update_booking,
 * samma väg som kalendern. dry saknas eller är 1: tiden rörs inte.
 * En bokning som inte är test flyttas aldrig.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_booking_move_test_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'moved' => false];
    }
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : !array_key_exists('dry', $input);
    $id = flow_booking_move_mail_test_one_id($input);
    if ($id <= 0) {
        return [
            'ok' => false,
            'error' => 'Ett boknings-id.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'moved' => false,
        ];
    }
    $row = $store->getBooking($id);
    if (!is_array($row)) {
        return [
            'ok' => false,
            'error' => 'Bokningen finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'moved' => false,
        ];
    }
    if (!flow_booking_customer_mail_is_test($row)) {
        return [
            'ok' => false,
            'error' => 'inte en testbokning',
            'status' => 409,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'moved' => false,
            'starts_at' => (string) ($row['starts_at'] ?? ''),
        ];
    }
    $start = function_exists('flow_parse_datetime') ? flow_parse_datetime((string) ($input['start'] ?? '')) : null;
    if ($start === null || $start === '') {
        return [
            'ok' => false,
            'error' => 'start saknas.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'moved' => false,
        ];
    }
    $end = flow_booking_move_test_end($row, $start);
    $rows = flow_booking_move_mail_rows_for($id);
    if ($dry || !function_exists('flow_update_booking')) {
        return [
            'ok' => $dry,
            'dry' => 1,
            'id' => $id,
            'moved' => false,
            'starts_at' => (string) ($row['starts_at'] ?? ''),
            'ends_at' => (string) ($row['ends_at'] ?? ''),
            'would_starts_at' => $start,
            'would_ends_at' => $end,
            'status' => $dry ? 200 : 400,
            'error' => $dry ? null : 'Flytten kan inte sparas.',
        ] + $rows;
    }
    try {
        $updated = flow_update_booking($store, $id, [
            'starts_at' => $start,
            'ends_at' => $end,
        ]);
    } catch (InvalidArgumentException $e) {
        return [
            'ok' => false,
            'error' => $e->getMessage(),
            'status' => 422,
            'dry' => 0,
            'id' => $id,
            'moved' => false,
            'starts_at' => (string) ($row['starts_at'] ?? ''),
        ];
    }
    $rows = flow_booking_move_mail_rows_for($id);

    return [
        'ok' => true,
        'dry' => 0,
        'id' => $id,
        'moved' => (string) ($updated['starts_at'] ?? '') === $start,
        'starts_at' => (string) ($updated['starts_at'] ?? ''),
        'ends_at' => (string) ($updated['ends_at'] ?? ''),
        'status' => 200,
    ] + $rows;
}

/**
 * booking.move_queue_clear. Tar bort en kvarliggande rad i booking_move_queue.
 * dry saknas eller är 1: raden ligger kvar. Gäller vilket boknings-id som helst.
 * Rör inte booking_move_sent och skickar inget mejl.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_booking_move_queue_clear_dispatch(FlowStore $store, array $input): array
{
    unset($store);
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'cleared' => false];
    }
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : !array_key_exists('dry', $input);
    $id = flow_booking_move_mail_test_one_id($input);
    if ($id <= 0) {
        return [
            'ok' => false,
            'error' => 'Ett boknings-id.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'cleared' => false,
        ];
    }
    $rows = flow_booking_move_mail_rows_for($id);
    $had = ($rows['booking_move_queue'] ?? []) !== [];
    if ($dry) {
        return [
            'ok' => true,
            'dry' => 1,
            'id' => $id,
            'cleared' => false,
            'status' => 200,
        ] + $rows;
    }
    flow_booking_move_mail_queue_delete($id);

    return [
        'ok' => true,
        'dry' => 0,
        'id' => $id,
        'cleared' => $had,
        'status' => 200,
    ] + flow_booking_move_mail_rows_for($id);
}

/**
 * booking.create_test. Skapar en testbokning för Huvudkontor eller Filial.
 * Bekräftelsen markeras som skickad. Inget mejl går. dry saknas eller är 1.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_booking_create_test_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'created' => false];
    }
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : !array_key_exists('dry', $input);
    $company = function_exists('flow_normalize_company') ? flow_normalize_company($input['company'] ?? null) : null;
    if ($company !== 'hq' && $company !== 'branch') {
        return [
            'ok' => false,
            'error' => 'company ska vara hq eller branch.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'created' => false,
        ];
    }
    $start = function_exists('flow_parse_datetime') ? flow_parse_datetime((string) ($input['start'] ?? '')) : null;
    if ($start === null || $start === '') {
        return [
            'ok' => false,
            'error' => 'start saknas.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'created' => false,
            'company' => $company,
        ];
    }
    $email = 'flytttest@example.com';
    $names = $company === 'branch' ? ['Kim'] : ['Elin'];
    if ($dry || !function_exists('flow_create_booking')) {
        return [
            'ok' => $dry,
            'dry' => 1,
            'created' => false,
            'company' => $company,
            'would_starts_at' => $start,
            'email' => $email,
            'is_test' => true,
            'status' => $dry ? 200 : 400,
        ];
    }
    try {
        $row = flow_create_booking($store, 'Flytttest', $names, $start, null, 'laddbox', [
            'company' => $company,
            'assignees' => $names,
            'email' => $email,
            'phone' => '',
            'address' => 'Testgatan 1',
        ], false);
    } catch (InvalidArgumentException $e) {
        return [
            'ok' => false,
            'error' => $e->getMessage(),
            'status' => 422,
            'dry' => 0,
            'created' => false,
            'company' => $company,
        ];
    }
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !flow_booking_customer_mail_is_test($row)) {
        return [
            'ok' => false,
            'error' => 'Testbokningen kunde inte skapas.',
            'status' => 400,
            'dry' => 0,
            'created' => false,
            'company' => $company,
            'id' => $id,
        ];
    }
    $slot = flow_booking_move_mail_slot((string) ($row['starts_at'] ?? ''));
    flow_sms_save_sent($id, [
        'starts_at' => $slot,
        'created_at' => (string) ($row['created_at'] ?? ''),
        'email' => true,
        'email_at' => flow_now(),
        'notified_starts_at' => $slot,
        'move_pending' => false,
        'sms' => false,
    ]);

    return [
        'ok' => true,
        'dry' => 0,
        'created' => true,
        'id' => $id,
        'company' => (string) ($row['company'] ?? $company),
        'starts_at' => (string) ($row['starts_at'] ?? ''),
        'ends_at' => (string) ($row['ends_at'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'is_test' => true,
        'confirmation_sent' => flow_sms_email_already_sent($id),
        'status' => 200,
    ];
}

/**
 * booking.delete_test. Tar bort en testbokning. En riktig kund rörs inte.
 * dry saknas eller är 1: bokningen ligger kvar.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_booking_delete_test_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'deleted' => false];
    }
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : !array_key_exists('dry', $input);
    $id = flow_booking_move_mail_test_one_id($input);
    if ($id <= 0) {
        return [
            'ok' => false,
            'error' => 'Ett boknings-id.',
            'status' => 400,
            'dry' => $dry ? 1 : 0,
            'deleted' => false,
        ];
    }
    $row = $store->getBooking($id);
    if (!is_array($row)) {
        return [
            'ok' => false,
            'error' => 'Bokningen finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'deleted' => false,
        ];
    }
    if (!flow_booking_customer_mail_is_test($row)) {
        return [
            'ok' => false,
            'error' => 'inte en testbokning',
            'status' => 409,
            'dry' => $dry ? 1 : 0,
            'id' => $id,
            'deleted' => false,
        ];
    }
    if ($dry) {
        return [
            'ok' => true,
            'dry' => 1,
            'id' => $id,
            'deleted' => false,
            'company' => (string) ($row['company'] ?? ''),
            'status' => 200,
        ];
    }
    flow_booking_move_mail_queue_delete($id);
    $deleted = method_exists($store, 'deleteBooking') && $store->deleteBooking($id);
    if (!$deleted) {
        return [
            'ok' => false,
            'error' => 'Bokningen kunde inte tas bort.',
            'status' => 400,
            'dry' => 0,
            'id' => $id,
            'deleted' => false,
        ];
    }

    return [
        'ok' => true,
        'dry' => 0,
        'id' => $id,
        'deleted' => $store->getBooking($id) === null,
        'status' => 200,
    ];
}

/** Minst två timmar orörd (senast ändrad) innan bekräftelsemejlet får gå. */
function flow_booking_mail_min_age_seconds(): int
{
    return 2 * 60 * 60;
}

/**
 * Senast ändrad. updated_at sätts vid skapande och flyttas vid varje ändring,
 * så en ändring innan mejlet gått startar om tvåtimmarsklockan.
 * Saknas updated_at används created_at. Den senare av de två vinner.
 */
function flow_booking_mail_last_changed(array $row): string
{
    $created = trim((string) ($row['created_at'] ?? ''));
    $updated = trim((string) ($row['updated_at'] ?? ''));
    if ($updated === '') {
        return $created;
    }
    if ($created === '') {
        return $updated;
    }
    return $updated >= $created ? $updated : $created;
}

/**
 * Öppen nedre gräns. Tickern väljer inte «skapad/ändrad inom senaste 4 timmarna».
 * Allt som varit orört minst två timmar och vars start inte är klart förbi kan mejlas en gång.
 */
function flow_booking_mail_due_from(): string
{
    return '1970-01-01 00:00:00';
}

/**
 * Store-frågan är updated_at < $until. En sekund läggs på så exakt två timmar ingår.
 */
function flow_booking_mail_due_until(string $nowSql): string
{
    $now = flow_booking_moment($nowSql);
    if ($now === null) {
        return $nowSql;
    }
    return $now
        ->modify('-' . flow_booking_mail_min_age_seconds() . ' seconds')
        ->modify('+1 second')
        ->format('Y-m-d H:i:s');
}

/** Redo när senast ändrad är minst två timmar före $nowSql. Tom stämpel är inte redo. */
function flow_booking_mail_age_ready(array $row, string $nowSql): bool
{
    $moment = flow_booking_moment(flow_booking_mail_last_changed($row));
    $now = flow_booking_moment($nowSql);
    if ($moment === null || $now === null) {
        return false;
    }
    return $moment->getTimestamp() <= $now->getTimestamp() - flow_booking_mail_min_age_seconds();
}

/**
 * Kundbekräftelse. Bara mejl, via system_mail, och bara när bokningen
 * varit orörd minst två timmar. Sparvägar anropar inte den här.
 * SMS skickas inte här. Det är påminnelsen «kommer imorgon» i flow_sms_tick.
 *
 * @return array{email: array{sent: bool, skipped: bool, error: ?string, reason: string}}
 */
function flow_booking_notify_customer(array $row): array
{
    $empty = flow_booking_channel_result(false, true, null, 'skip');
    try {
        if (($row['status'] ?? 'booked') === 'cancelled' || flow_sol_calendar_customer_mail_blocked($row)) {
            $result = ['email' => $empty];
        } elseif (!flow_booking_mail_age_ready($row, flow_now())) {
            $result = ['email' => flow_booking_channel_result(false, true, null, 'wait')];
        } else {
            $result = ['email' => flow_booking_send_customer_mail($row)];
        }
    } catch (Throwable $e) {
        $message = trim($e->getMessage());
        if ($message === '') {
            $message = 'Kundbekräftelsen kunde inte skickas.';
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('email', $message);
        }
        $result = ['email' => flow_booking_channel_result(false, false, $message, 'error')];
    }
    $GLOBALS['_FLOW_BOOKING_NOTIFY'] = $result;
    return $result;
}

function flow_booking_notify_notice(?array $result): string
{
    if (!is_array($result)) {
        return '';
    }
    $email = is_array($result['email'] ?? null) ? $result['email'] : [];
    if (!empty($email['sent'])) {
        return 'Bekräftelsemejl skickat.';
    }
    if (!empty($email['error'])) {
        return 'Bekräftelsemejlet gick inte iväg.';
    }
    return '';
}

function flow_booking_saved_flash(string $base): string
{
    $notice = flow_booking_notify_notice(
        isset($GLOBALS['_FLOW_BOOKING_NOTIFY']) && is_array($GLOBALS['_FLOW_BOOKING_NOTIFY'])
            ? $GLOBALS['_FLOW_BOOKING_NOTIFY']
            : null
    );
    $text = $notice !== '' ? $base . ' ' . $notice : $base;
    $outlook = trim((string) ($GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE'] ?? ''));
    if ($outlook !== '') {
        $text .= ' ' . $outlook;
    }
    $overlap = trim((string) ($GLOBALS['_FLOW_BOOKING_OVERLAP_NOTE'] ?? ''));
    if ($overlap !== '') {
        $text .= ' ' . $overlap;
    }
    return $text;
}

/** En gång per bokning. Oberoende av starts_at och av om updated_at flyttats efteråt. */
function flow_sms_email_already_sent(int $bookingId): bool
{
    if ($bookingId <= 0) {
        return true;
    }
    $row = flow_sms_sent_store()[(string) $bookingId] ?? null;
    return is_array($row) && !empty($row['email']);
}

function flow_sms_tick_token_ok(): bool
{
    $expected = trim((string) (flow_suresms_config()['tick_token'] ?? ''));
    return flow_incoming_token_ok($expected);
}

function flow_booking_job_type(array $row): string
{
    if (function_exists('flow_job_types_from_row')) {
        $jobs = flow_job_types_from_row($row);
        foreach ($jobs as $job) {
            if ($job !== 'sol') {
                return $job;
            }
        }
        return $jobs[0] ?? '';
    }
    $job = strtolower(trim((string) ($row['job_type'] ?? '')));
    if (function_exists('flow_normalize_job_type')) {
        $normalized = flow_normalize_job_type($job !== '' ? $job : null);
        if ($normalized !== null) {
            return $normalized;
        }
    }
    return $job;
}

function flow_booking_first_name(array $row): string
{
    $name = trim((string) ($row['customer_name'] ?? ''));
    if ($name === '') {
        return '';
    }
    $parts = preg_split('/\s+/', $name) ?: [];
    return trim((string) ($parts[0] ?? ''));
}

/** @return array{day: string, clock: string} */
function flow_booking_when(array $row): array
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $start = new DateTimeImmutable((string) $row['starts_at'], $tz);
    $end = new DateTimeImmutable((string) ($row['ends_at'] ?? $row['starts_at']), $tz);
    $day = flow_sv_weekday($start) . ' ' . $start->format('j') . ' ' . flow_sv_month($start);
    $allDay = $start->format('H:i') === '00:00' && $end->format('H:i') === '00:00' && $end > $start;
    if ($allDay) {
        return ['day' => $day, 'clock' => ''];
    }
    $from = (int) $start->format('G');
    $sameDay = $start->format('Y-m-d') === $end->format('Y-m-d');
    $toHour = (int) $end->format('G');
    $toMin = (int) $end->format('i');
    if ($sameDay && $end > $start && $toMin === 0 && $toHour !== $from) {
        return ['day' => $day, 'clock' => 'kl ' . $from . '–' . $toHour];
    }
    return ['day' => $day, 'clock' => 'kl ' . $from];
}

function flow_sms_letter(): string
{
    return '{brand} kommer imorgon{klocka}.';
}

function flow_sms_visit_is_today(array $row, ?DateTimeImmutable $now = null): bool
{
    $tz = new DateTimeZone('Europe/Stockholm');
    $now ??= new DateTimeImmutable('now', $tz);
    try {
        $start = new DateTimeImmutable((string) ($row['starts_at'] ?? ''), $tz);
    } catch (Throwable) {
        return false;
    }

    return $start->format('Y-m-d') === $now->setTimezone($tz)->format('Y-m-d');
}

function flow_notiser_booking_company(array $row): string
{
    $company = function_exists('flow_calendar_mail_company') ? flow_calendar_mail_company($row) : (string) ($row['company'] ?? '');
    return flow_company_pick($company);
}

function flow_sms_text(array $row): string
{
    // Samma bolag som mejl-From: flow_calendar_mail_company, sedan
    // flow_system_mail_from_name (Demo Energi Huvudkontor / Demo Energi Filial).
    $brand = flow_system_mail_from_name(flow_calendar_mail_company($row));
    $tz = new DateTimeZone(date_default_timezone_get());
    $start = new DateTimeImmutable((string) $row['starts_at'], $tz);
    $end = new DateTimeImmutable((string) ($row['ends_at'] ?? $row['starts_at']), $tz);
    $allDay = $start->format('H:i') === '00:00' && $end->format('H:i') === '00:00' && $end > $start;
    $klocka = '';
    if (!$allDay) {
        $from = (int) $start->format('G');
        $sameDay = $start->format('Y-m-d') === $end->format('Y-m-d');
        $toHour = (int) $end->format('G');
        $toMin = (int) $end->format('i');
        if ($sameDay && $end > $start && $toMin === 0 && $toHour !== $from) {
            $klocka = ' kl ' . $from . '–' . $toHour;
        } else {
            $klocka = ' kl ' . $from;
        }
    }
    $job = flow_booking_job_type($row);
    if (!in_array($job, ['laddbox', 'batteri', 'sol', 'service'], true)) {
        $job = 'service';
    }
    $letter = flow_sms_letter();
    if (function_exists('flow_notiser_text')) {
        $letter = flow_notiser_text('sms-' . $job . '-' . flow_notiser_booking_company($row), $letter);
    }
    if (flow_sms_visit_is_today($row)) {
        $letter = str_replace('imorgon', 'idag', $letter);
    }
    return strtr($letter, ['{brand}' => $brand, '{klocka}' => $klocka]);
}

function flow_email_service_letter(): string
{
    return 'Bokad tid: {nar}.';
}

function flow_email_text(array $row): string
{
    $letter = flow_email_service_letter();
    if (function_exists('flow_notiser_text')) {
        $letter = flow_notiser_text('bekraft-service-' . flow_notiser_booking_company($row), $letter);
    }
    return strtr($letter, flow_email_visit_tokens($row));
}

function flow_email_laddbox_subject(array $row): string
{
    // Ämnet och brevet är kundens (kunder/<mapp>, krok templates). Utan dem finns inget laddbox-mejl.
    $prefix = flow_ext_template('laddbox_bekraftelse_amne');
    if (!is_string($prefix)) {
        return '';
    }
    $when = flow_booking_when($row);
    $subject = $prefix . ' ' . $when['day'];
    if ($when['clock'] !== '') {
        $subject .= ' ' . $when['clock'];
    }
    return $subject;
}

/** Kundens brevtext (krok templates, nyckel laddbox_bekraftelse_brev); utan den tomt. */
function flow_email_laddbox_letter(): string
{
    $letter = flow_ext_template('laddbox_bekraftelse_brev');

    return is_string($letter) ? $letter : '';
}

function flow_email_visit_tokens(array $row): array
{
    $when = flow_booking_when($row);
    $first = flow_booking_first_name($row);
    return [
        '{hello}' => $first !== '' ? 'Hej ' . $first . ',' : 'Hej,',
        '{nar}' => $when['clock'] !== '' ? $when['day'] . ' ' . $when['clock'] : $when['day'],
    ];
}

function flow_email_laddbox_text(array $row): string
{
    $letter = flow_email_laddbox_letter();
    if ($letter === '') {
        return flow_email_text($row);
    }
    if (function_exists('flow_notiser_text')) {
        $letter = flow_notiser_text('bekraft-laddbox-' . flow_notiser_booking_company($row), $letter);
    }
    return strtr($letter, flow_email_visit_tokens($row));
}

function flow_email_batteri_subject(array $row): string
{
    $when = flow_booking_when($row);
    $subject = 'Installation av batteri ' . $when['day'];
    if ($when['clock'] !== '') {
        $subject .= ' ' . $when['clock'];
    }
    return $subject;
}

/** Kundens brevtext (krok templates, nyckel batteri_bekraftelse_brev); utan den en kort neutral standardtext. */
function flow_email_batteri_letter(): string
{
    $text = flow_ext_template('batteri_bekraftelse_brev');

    return is_string($text) && $text !== '' ? $text : "{hello}\n\nVi kommer hem till dig {nar} och sätter upp ditt batteri.\n\nBehöver du flytta tiden, säg till i god tid innan.";
}

function flow_email_batteri_text(array $row): string
{
    $letter = flow_email_batteri_letter();
    if (function_exists('flow_notiser_text')) {
        $letter = flow_notiser_text('bekraft-batteri-' . flow_notiser_booking_company($row), $letter);
    }
    return strtr($letter, flow_email_visit_tokens($row));
}

function flow_email_sol_subject(array $row): string
{
    $when = flow_booking_when($row);
    $subject = 'Installation av solceller ' . $when['day'];
    if ($when['clock'] !== '') {
        $subject .= ' ' . $when['clock'];
    }
    return $subject;
}

function flow_email_sol_letter(): string
{
    return "{hello}\n\n"
        . "Vi kommer hem till dig {nar} och påbörjar installation av solceller med batteri.\n\n"
        . "Du behöver inte vara hemma hela tiden. Installationen kommer ta flera dagar.\n\n"
        . "Inför besöket:\n\n"
        . "Frigör vägen till elcentral, mätarskåp och platsen där batteriet ska stå.\n\n"
        . "Om kabeln ska i marken: det gula röret (50 mm, med dragtråd) ska redan ligga. Säg till om det inte är gjort, så flyttar vi tiden.\n\n"
        . "Skicka wifi-namn och lösenord på mejl eller SMS.\n\n"
        . "Materialet levereras ungefär en vecka innan. Du får ett separat meddelande om vilken dag. Du behöver inte vara hemma då, men försök svara i telefonen.\n\n"
        . 'Behöver du flytta tiden, säg till senast 72 timmar innan.';
}

function flow_email_sol_text(array $row): string
{
    $letter = flow_email_sol_letter();
    if (function_exists('flow_notiser_text')) {
        $letter = flow_notiser_text('bekraft-sol-' . flow_notiser_booking_company($row), $letter);
    }
    return strtr($letter, flow_email_visit_tokens($row));
}

function flow_branch_confirm_mail_from(): string
{
    // Sam: avsändare är Filials kontakt@ (config companies), aldrig contact@.
    return flow_company_contact_email('branch');
}

function flow_branch_confirm_sms_from(): string
{
    return '';
}

/** From på bekräftelsemejl för en Filial-bokning. null lämnar bolagets vanliga From. */
function flow_booking_confirm_mail_from(array $row): ?string
{
    if (!function_exists('flow_calendar_mail_company') || flow_calendar_mail_company($row) !== 'branch') {
        return null;
    }
    if (!in_array(flow_booking_job_type($row), ['laddbox', 'batteri', 'sol'], true)) {
        return null;
    }
    return flow_branch_confirm_mail_from();
}

/** Filial-solceller får inget SMS. Huvudkontor-sol skickas som tidigare. */
function flow_booking_confirm_skips_sms(array $row): bool
{
    // Kundens regel (krok templates, sms_skip). Utan den hoppas inget över.
    $skip = flow_ext_template('sms_skip');

    return is_callable($skip) && (bool) $skip($row);
}

/** Jobbtyperna som får påminnelse-SMS (krok templates, sms_job_types). Utan den inga. @return list<string> */
function flow_sms_reminder_job_types(): array
{
    $types = flow_ext_template('sms_job_types');

    return is_array($types) ? array_values(array_map('strval', $types)) : [];
}

/**
 * Påminnelse-SMS bara för batteri, solceller och laddbox.
 * Service, tom produkt och Outlook-möten utan den taggen får inget.
 */
function flow_booking_sms_allowed(array $row): bool
{
    if (!flow_sms_addon_enabled() || flow_booking_confirm_skips_sms($row)) {
        return false;
    }
    $jobs = function_exists('flow_job_types_from_row') ? flow_job_types_from_row($row) : [];
    foreach (flow_sms_reminder_job_types() as $job) {
        if (in_array($job, $jobs, true)) {
            return true;
        }
    }
    return false;
}

/** SureSMS-avsändare för Filial laddbox och batteri. null använder config. */
function flow_booking_confirm_sms_from(array $row): ?string
{
    if (flow_booking_confirm_skips_sms($row)) {
        return null;
    }
    // Kundens avsändare (krok templates, sms_from). Utan den används configs avsändare.
    $from = flow_ext_template('sms_from');
    $value = is_callable($from) ? $from($row) : null;

    return is_string($value) && $value !== '' ? $value : null;
}

/**
 * SureSMS-query. from läggs bara in när config har nyckeln för bolaget
 * (from för Huvudkontor, from_branch för Filial) och värdet inte är tomt.
 * Saknas nyckeln skickas ingen from, samma som tidigare.
 * $fromOverride vinner och används för Filial-bekräftelser (+46700000003).
 *
 * @param array<string, mixed> $cfg
 * @return array<string, string>
 */
function flow_sms_request_query(string $to, string $text, ?string $company, array $cfg, ?string $fromOverride = null): array
{
    $query = [
        'login' => trim((string) ($cfg['login'] ?? 'APIKey')),
        'password' => trim((string) ($cfg['password'] ?? '')),
        'to' => $to,
        'Text' => $text,
    ];
    $override = trim((string) $fromOverride);
    if ($override !== '') {
        $query['from'] = $override;
        return $query;
    }
    $fromKey = flow_system_mail_company($company) === 'branch' ? 'from_branch' : 'from';
    if (array_key_exists($fromKey, $cfg)) {
        $from = trim((string) $cfg[$fromKey]);
        if ($from !== '') {
            $query['from'] = $from;
        }
    }
    return $query;
}

/**
 * SMS är ett betalt tillägg (feature.sms i tenant_settings, satt av plattformsadmin). Kundens standard kommer ur kroken
 * feature_defaults; saknas den är SMS av. Går något fel vid läsningen gäller standarden.
 */
function flow_sms_addon_enabled(): bool
{
    $d = flow_ext('feature_defaults');
    $default = is_array($d) && ($d['sms'] ?? false) === true;
    try {
        if (!function_exists('flow_tenant_feature')) {
            require_once __DIR__ . '/platform_admin.php';
        }

        return flow_tenant_feature('sms', $default);
    } catch (Throwable) {
        return $default;
    }
}

/**
 * Tillåtna SMS-syften (Jonathan 2026-12-08: SMS bara för kalenderns mötesbekräftelser; 2026-12-09: «sms för
 * e-signering är okej», så esign_otp är påslaget från 2026-12-09). EN central lista.
 * Slå på ett syfte igen genom att lägga det här. Syftena som finns i koden:
 *   calendar   bokningsbekräftelse och påminnelse från kalendern (sms_tick, omkörning av hållen bokningsnotis) PÅ
 *   esign_otp  SMS-kod vid e-signering (src/esign_otp.php) PÅ sedan 2026-12-09
 *   integ_test test-SMS under Inställningar > Integrationer
 *   no_email   «ingen mejladress»-SMS (src/inkorg_no_email.php, kräver även sms_purpose i anropet där)
 * Utan syfte (inget sms_purpose och inte booking_notice med booking_id > 0) nekas SMS:et.
 *
 * @return list<string>
 */
function flow_sms_allowed_purposes(): array
{
    // Testkrok: tester som kör integrationstest eller no_email mot en mock lägger till syftet här.
    // Tandlös i produktion: läses bara när testmarkör eller testskript finns.
    $isTest = (function_exists('flow_sms_test_marker_set') && flow_sms_test_marker_set())
        || (function_exists('flow_sms_argv_is_test') && flow_sms_argv_is_test());
    $extra = $isTest ? ($GLOBALS['_FLOW_SMS_PURPOSES_TEST'] ?? []) : [];

    return array_values(array_unique(array_merge(['calendar', 'esign_otp'], is_array($extra) ? array_map('strval', $extra) : [])));
}

/** Syftet för ett SMS-anrop. Tom sträng = okänt syfte, som nekas (fail-closed). */
function flow_sms_purpose(array $opts): string
{
    $given = strtolower(trim((string) ($opts['sms_purpose'] ?? '')));
    if ($given !== '') {
        return preg_match('/\A[a-z0-9_]{1,32}\z/', $given) === 1 ? $given : '';
    }

    // send_guards omkörning sätter bara guard_template: bara en riktig bokningsnotis (booking_id > 0) räknas som kalender.
    return (string) ($opts['guard_template'] ?? '') === 'booking_notice' && flow_sms_booking_id($opts) > 0 ? 'calendar' : '';
}

/** Bokning-id för ett SMS-anrop: booking['id'] först, sedan opts['booking_id']. Samma ordning för syfte och kö-jobb. */
function flow_sms_booking_id(array $opts): int
{
    $booking = is_array($opts['booking'] ?? null) ? $opts['booking'] : [];

    return (int) ($booking['id'] ?? $opts['booking_id'] ?? 0);
}

/** Nekad sändning: en info-notering (grön, ytan är inte akut) per syfte och bolag och timme. Ingen text, ingen mottagare. */
function flow_sms_purpose_denied_log(string $purpose, ?string $company): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $label = $purpose === '' ? 'okänt' : $purpose;
    $co = trim((string) $company);
    flow_log_app_error('avstangd_sms', 'SKIPPED: SMS nekat, syfte ' . $label . ($co !== '' ? ', bolag ' . $co : ''), [
        'level' => 'info',
        'fingerprint' => hash('sha256', 'sms-syfte-av|' . $label . '|' . $co),
        'dedupe_seconds' => 3600,
        'skip_request' => true,
    ]);
}

function flow_sms_send(string $to, string $text, ?string $company = null, ?string $fromOverride = null, array $opts = []): array
{
    if (isset($GLOBALS['FLOW_SMS_SEND_WATCH']) && is_callable($GLOBALS['FLOW_SMS_SEND_WATCH'])) {
        ($GLOBALS['FLOW_SMS_SEND_WATCH'])();
    }
    $purpose = flow_sms_purpose($opts);
    if (!in_array($purpose, flow_sms_allowed_purposes(), true)) {
        flow_sms_purpose_denied_log($purpose, $company);

        return ['ok' => false, 'error' => 'SMS av: bara mötesbekräftelser i kalendern och e-signering', 'skipped' => true, 'reason' => 'sms-syfte-av', 'sent' => 0, 'purpose' => $purpose];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte', 'sent' => 0];
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('sms');
        return ['ok' => false, 'error' => 'SMS är avstängt under sammanslagning och import.'];
    }
    if (function_exists('flow_demo_open_sms_block') && ($demoSms = flow_demo_open_sms_block()) !== '') {
        return ['ok' => false, 'error' => $demoSms, 'skipped' => true, 'reason' => 'demo', 'sent' => 0];
    }
    if (function_exists('flow_test_lead_send_probe')
        && !(function_exists('flow_test_lead_selftest_active') && flow_test_lead_selftest_active())) {
        $probe = flow_test_lead_send_probe('sms', $to, $opts);
        if ($probe['test']) {
            flow_test_lead_log('sms', (string) $probe['reason'], (string) $probe['email'], (string) $probe['phone']);
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead', 'sent' => 0];
        }
    }
    if (!flow_sms_addon_enabled()) {
        return ['ok' => false, 'error' => 'SMS ingår inte i kundens abonnemang', 'skipped' => true, 'reason' => 'sms-av', 'sent' => 0];
    }
    if (isset($GLOBALS['FLOW_SMS_SEND']) && is_callable($GLOBALS['FLOW_SMS_SEND'])) {
        $mocked = ($GLOBALS['FLOW_SMS_SEND'])($to, $text, $company, $fromOverride);
        return is_array($mocked) ? $mocked : ['ok' => false, 'error' => 'SMS-svaret var fel'];
    }
    $cfg = flow_suresms_config();
    $password = trim((string) ($cfg['password'] ?? ''));
    if ($password === '') {
        $out = ['ok' => false, 'error' => 'SureSMS-nyckel saknas'];
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', $out['error']);
        }
        return $out;
    }
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $smsJob = ['to' => $to, 'text' => $text, 'company' => $company, 'from' => $fromOverride];
        $booking = is_array($opts['booking'] ?? null) ? $opts['booking'] : [];
        $bookingId = flow_sms_booking_id($opts);
        $startsAt = (string) ($booking['starts_at'] ?? $opts['starts_at'] ?? '');
        if ($bookingId > 0) {
            $smsJob['booking_id'] = $bookingId;
        }
        if ($startsAt !== '') {
            $smsJob['starts_at'] = $startsAt;
        }
        $gate = flow_send_guard_gate('sms', $to, $text, [
            'template' => (string) ($opts['guard_template'] ?? 'sms'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'sms',
            'job' => $smsJob,
            'booking' => $booking,
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
        }
    }
    try {
    if (flow_sms_carrier_mode() !== 'real') {
        $out = flow_sms_carrier()->send($to, $text, $company, $fromOverride, $opts);
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    }
    $query = flow_sms_request_query($to, $text, $company, $cfg, $fromOverride);
    $url = 'https://api.suresms.com/script/v3/sendsms.aspx?' . http_build_query($query);
    $transport = flow_integration_run('sms', 'deliver', 'https://api.suresms.com/script/v3/sendsms.aspx', function () use ($url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        // Anslutningen ligger kvar: anropet skriver eller en databasrad sparas efteråt.
        $raw = flow_isolation_curl_exec($ch, 'sms');
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['raw' => $raw, 'code' => $code, 'error' => $err];
    }, ['raw' => false, 'code' => 0, 'error' => '']);
    $raw = $transport['raw'] ?? false;
    $err = (string) ($transport['error'] ?? '');
    $code = (int) ($transport['code'] ?? 0);
    if ($raw === false) {
        $out = ['ok' => false, 'error' => $err !== '' ? $err : 'Ingen kontakt med SureSMS'];
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', $out['error']);
        }
        return $out;
    }
    $body = trim((string) $raw);
    $ok = $code === 200 && stripos($body, 'error') === false && $body !== '';
    $out = ['ok' => $ok, 'error' => $ok ? null : ($body !== '' ? $body : 'HTTP ' . $code)];
    if (!$ok && function_exists('flow_log_app_error')) {
        flow_log_app_error('sms', (string) ($out['error'] ?? 'SMS misslyckades'));
    }
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

/**
 * Bolag för kundbekräftelse från kalender-tick.
 * Samma ordning som flow_create_booking: sparad company, annars
 * flow_infer_company_from_names på tilldelade utan bolagsfilter.
 * Saknas båda blir det kundens första bolag (kund 1: hq). Adress och ort används inte.
 */
function flow_calendar_mail_company(array $row): string
{
    if (function_exists('flow_normalize_company')) {
        $explicit = flow_normalize_company($row['company'] ?? null);
        if ($explicit !== null) {
            return $explicit;
        }
    }
    $names = [];
    if (function_exists('flow_parse_assignees')) {
        if (array_key_exists('assignees', $row) && $row['assignees'] !== null && $row['assignees'] !== '') {
            $names = flow_parse_assignees($row['assignees']);
        }
        if ($names === [] && array_key_exists('assignee', $row)) {
            $names = flow_parse_assignees($row['assignee'] ?? '');
        }
    }
    if ($names !== [] && function_exists('flow_infer_company_from_names')) {
        $inferred = flow_infer_company_from_names($names);
        if (is_string($inferred) && $inferred !== '') {
            return $inferred;
        }
    }
    return flow_company_fallback();
}

function flow_sms_tick_absorb_mail(array $result, int $id, int &$sentMail, int &$skipped, array &$errors): void
{
    if (!empty($result['sent'])) {
        $sentMail++;
        return;
    }
    if (!empty($result['error'])) {
        $errors[] = ['id' => $id, 'channel' => 'email', 'error' => (string) $result['error']];
        return;
    }
    if (!empty($result['skipped']) && ($result['reason'] ?? '') === 'no-email') {
        $skipped++;
    }
}

function flow_sms_tick(FlowStore $store): array
{
    // Samma regel som flow_sms_cron_tenant_guard (sms-cron.php): bokningar, notiser och jobb är inte per kund än.
    if (flow_tenant_param() !== 1) {
        return ['ok' => true, 'sent' => 0, 'sent_email' => 0, 'skipped' => 0, 'checked' => 0, 'errors' => [], 'ej_per_kund' => 1];
    }
    if (function_exists('flow_data_maintenance') && flow_data_maintenance() && empty($GLOBALS['_FLOW_DATA_MIGRATE'])) {
        return [
            'ok' => true,
            'paused' => 1,
            'maintenance' => 1,
            'sent' => 0,
            'sent_email' => 0,
            'skipped' => 0,
            'checked' => 0,
            'errors' => [],
            'outlook' => ['ok' => true, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0],
        ];
    }
    if (function_exists('flow_job_overlap_acquire') && !flow_job_overlap_acquire()) {
        return [
            'ok' => true,
            'sent' => 0,
            'sent_email' => 0,
            'skipped' => 0,
            'checked' => 0,
            'errors' => [],
            'outlook' => ['ok' => true, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0],
            'busy' => 1,
        ];
    }
    try {
        return flow_sms_tick_locked($store);
    } finally {
        if (function_exists('flow_job_overlap_release')) {
            flow_job_overlap_release();
        }
    }
}

function flow_sms_tick_locked(FlowStore $store): array
{
    $slot = function_exists('flow_db_slot_acquire') ? flow_db_slot_acquire(2) : null;
    if ($slot === null && function_exists('flow_db_slot_acquire')) {
        $wait = (int) ($GLOBALS['_FLOW_PDO_RETRY_US'] ?? 150000);
        if ($wait > 0) {
            usleep($wait);
        }
        $slot = flow_db_slot_acquire(2);
    }
    if ($slot === null && function_exists('flow_db_slot_acquire')) {
        return [
            'ok' => true,
            'sent' => 0,
            'sent_email' => 0,
            'skipped' => 0,
            'checked' => 0,
            'errors' => [],
            'outlook' => ['ok' => true, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0],
            'busy' => 1,
        ];
    }
    // sms_sent läses en gång per körning (fynd 27). Minnet töms vid varje skrivning och här efteråt.
    flow_sms_memo('begin');
    try {
        return flow_sms_tick_run($store);
    } finally {
        flow_sms_memo('end');
        if (function_exists('flow_db_slot_release')) {
            flow_db_slot_release($slot);
        }
    }
}

function flow_sms_tick_run(FlowStore $store): array
{
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return [
            'ok' => true,
            'paused' => 1,
            'sent' => 0,
            'sent_email' => 0,
            'skipped' => 0,
            'checked' => 0,
            'errors' => [],
        ];
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $now = new DateTimeImmutable('now', $tz);
    $nowSql = $now->format('Y-m-d H:i:s');
    // Webbhotellets cron anropar sms-tick varannan timme. Ingen ny cron.
    // SMS är påminnelsen «kommer imorgon»: start i (now, now+18h].
    // Bara batteri, solceller och laddbox. Service och möten utan den taggen hoppas över.
    // starts_at <= now hoppas över. Det är inte en bekräftelse vid bokningen.
    // Bekräftelsemejl går en gång när bokningen varit orörd minst två timmar
    // (senast ändrad = updated_at). En ändring innan mejlet gått flyttar
    // updated_at och startar om klockan. Inte same-minute, och inte ett
    // fönster för «skapad/ändrad inom senaste 4 timmarna».
    // Starten måste ligga klart före nu för att mejlet ska hoppas över.
    // Har bekräftelsen redan gått och tiden ändrats ligger en väntande flyttpost
    // (BOOKING_MOVE_MAIL, av som standard). Den här sms-cron-körningen skickar
    // sluttiden. Vitlistade testbokningar tas även när flaggan är av.
    // Ingen extra väntan, och inte 5-minuters-tickern.
    $smsTo = $now->modify('+18 hours')->format('Y-m-d H:i:s');
    $dueSms = flow_sms_reminder_select($store, $nowSql, $smsTo);
    $dueMail = [];
    // Samma gräns som flow_booking_mail_start_clearly_past. PHP-filtret nedan ligger kvar som skydd (fynd 27).
    $startsFrom = $now->modify('-15 minutes')->format('Y-m-d H:i:s');
    foreach ($store->bookingsUpdatedBetween(flow_booking_mail_due_from(), flow_booking_mail_due_until($nowSql), $startsFrom) as $row) {
        if (flow_booking_mail_start_clearly_past($row, $nowSql)) {
            continue;
        }
        if (!flow_booking_mail_age_ready($row, $nowSql)) {
            continue;
        }
        $dueMail[] = $row;
    }

    $sentSms = 0;
    $sentMail = 0;
    $skipped = 0;
    $errors = [];

    foreach ($dueSms as $row) {
        $id = (int) $row['id'];
        $starts = (string) $row['starts_at'];
        $done = flow_sms_sent_row($id, $starts);
        if (flow_sms_starts_at_passed($row, $nowSql)) {
            $skipped++;
            continue;
        }
        if (function_exists('flow_contacts_strict_booking_unlinked') && flow_contacts_strict_booking_unlinked($row)) {
            continue;
        }
        $shown = flow_sms_shown_booking($row);
        if (function_exists('flow_contacts_strict_block')) {
            $block = flow_contacts_strict_block($row, 'sms');
            if ($block !== '') {
                $errors[] = ['id' => $id, 'channel' => 'sms', 'error' => $block];
                $skipped++;
                continue;
            }
        }
        $phone = trim((string) ($shown['phone'] ?? ''));
        if (!empty($done['sms']) || $phone === '') {
            continue;
        }
        $toNumber = function_exists('flow_norm_phone') ? flow_norm_phone($phone) : '';
        if ($toNumber === '' || !str_starts_with($toNumber, '+')) {
            continue;
        }
        if (!flow_booking_sms_allowed($shown)) {
            continue;
        }
        if (function_exists('flow_test_lead_strict')) {
            $testBooking = flow_test_lead_strict([
                'email' => (string) ($shown['email'] ?? ''),
                'is_test' => !empty($shown['is_test']),
                'flag_reason' => (string) ($shown['flag_reason'] ?? ''),
            ]);
            // Testspärren gäller om radens kopia ELLER kontakten är test.
            if (!$testBooking['test']) {
                $testRaw = flow_test_lead_strict([
                    'email' => (string) ($row['email'] ?? ''),
                    'is_test' => !empty($row['is_test']),
                    'flag_reason' => (string) ($row['flag_reason'] ?? ''),
                ]);
                if ($testRaw['test']) {
                    $testBooking = $testRaw;
                }
            }
            if ($testBooking['test']) {
                flow_test_lead_log('sms', (string) $testBooking['reason'], (string) $testBooking['email'], (string) ($testBooking['phone'] !== '' ? $testBooking['phone'] : $phone));
                $skipped++;
                continue;
            }
        }
        $smsClaim = flow_sms_channel_claim($id, $starts, 'sms');
        if ($smsClaim === 'held' || $smsClaim === 'sent') {
            continue;
        }
        if ($smsClaim === 'unstored') {
            $errors[] = ['id' => $id, 'channel' => 'sms', 'error' => 'sms_sent-anspråk'];
            continue;
        }
        $noticeId = function_exists('flow_notiser_booking_notice_id') ? flow_notiser_booking_notice_id($row, 'sms') : '';
        $sendSms = static function () use ($toNumber, $shown, $phone): array {
            if (!function_exists('flow_booking_ports')) {
                require_once __DIR__ . '/bookings/integrations.php';
            }

            return flow_booking_ports()->sendSms(
                $toNumber,
                flow_sms_text($shown),
                flow_calendar_mail_company($shown),
                flow_booking_confirm_sms_from($shown),
                [
                    'sms_purpose' => 'calendar',
                    'guard_template' => 'booking_notice',
                    'guard_mode' => 'auto',
                    'guard_via' => 'auto',
                    'guard_actor' => 'system',
                    'email' => (string) ($shown['email'] ?? ''),
                    'name' => (string) ($shown['customer_name'] ?? ''),
                    'phone' => $phone,
                    'booking' => $shown,
                ]
            );
        };
        $result = function_exists('flow_notiser_send') && $noticeId !== ''
            ? flow_notiser_send($noticeId, $sendSms)
            : $sendSms();
        if (!empty($result['skipped']) && ($result['reason'] ?? '') === 'notis-av') {
            flow_sms_channel_release($id, 'sms', $starts);
            continue;
        }
        if (!empty($result['queued'])) {
            flow_sms_queued_mark($id, $starts);
            continue;
        }
        if (flow_sms_provider_delivered($result)) {
            $done['sms'] = true;
            $done['sms_at'] = flow_now();
            $done['starts_at'] = $starts;
            flow_sms_record_sent($id, $done, $row, 'sms');
            $sentSms++;
        } else {
            flow_sms_channel_release($id, 'sms', $starts);
            $errors[] = ['id' => $id, 'channel' => 'sms', 'error' => (string) ($result['error'] ?? 'fel')];
        }
    }

    foreach ($dueMail as $row) {
        if (flow_sms_email_already_sent((int) $row['id'])) {
            continue;
        }
        $shownMail = flow_sms_shown_booking($row);
        if (function_exists('flow_test_lead_strict')) {
            $testBooking = flow_test_lead_strict([
                'email' => (string) ($shownMail['email'] ?? ''),
                'is_test' => !empty($shownMail['is_test']),
                'flag_reason' => (string) ($shownMail['flag_reason'] ?? ''),
            ]);
            // Testspärren gäller om radens kopia ELLER kontakten är test.
            if (!$testBooking['test']) {
                $testRaw = flow_test_lead_strict([
                    'email' => (string) ($row['email'] ?? ''),
                    'is_test' => !empty($row['is_test']),
                    'flag_reason' => (string) ($row['flag_reason'] ?? ''),
                ]);
                if ($testRaw['test']) {
                    $testBooking = $testRaw;
                }
            }
            if ($testBooking['test']) {
                flow_test_lead_log('kvitto', (string) $testBooking['reason'], (string) $testBooking['email'], (string) $testBooking['phone']);
                $skipped++;
                continue;
            }
        }
        flow_sms_tick_absorb_mail(flow_booking_send_customer_mail($row), (int) $row['id'], $sentMail, $skipped, $errors);
    }

    if (flow_booking_move_mail_enabled() || flow_booking_move_mail_test_ids() !== []) {
        try {
            $move = flow_booking_move_mail_drain($store);
            $sentMail += (int) ($move['sent'] ?? 0);
            foreach ($move['errors'] as $err) {
                $errors[] = $err;
            }
        } catch (Throwable) {
        }
    }

    if (function_exists('send_guard_drain')) {
        try {
            send_guard_drain(['exclude_booking' => false]);
        } catch (Throwable) {
        }
    }

    if (function_exists('flow_external_tick')) {
        try {
            flow_external_tick($store);
        } catch (Throwable) {
        }
    }
    if (function_exists('flow_inkorg_mail_poll')) {
        try {
            flow_inkorg_mail_poll();
        } catch (Throwable) {
        }
    }

    $outlook = ['ok' => true, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0];
    if (function_exists('flow_outlook_pull')) {
        try {
            $outlook = flow_outlook_pull($store);
        } catch (Throwable) {
            $outlook = ['ok' => false, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0];
        }
    }

    return [
        'ok' => $errors === [],
        'sent' => $sentSms,
        'sent_email' => $sentMail,
        'skipped' => $skipped,
        'checked' => count($dueSms) + count($dueMail),
        'errors' => $errors,
        'outlook' => $outlook,
    ];
}

/**
 * Samma urval som påminnelse-SMS i flow_sms_tick_run: bokade rader som
 * överlappar [from, to). Ingen mejlkö och inget utskick.
 *
 * @return list<array<string, mixed>>
 */
function flow_sms_reminder_select(FlowStore $store, string $from, string $to): array
{
    return $store->bookingsBetween($from, $to);
}
