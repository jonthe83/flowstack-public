<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/notiser/NotisRepository.php';
require_once __DIR__ . '/demo_notiser.php';

/**
 * Notiser till slutkund. Domän: regler, mallar och grinden före utskick.
 * SQL mot notis_sends, notis_history och notis_switches ligger i NotisRepository.
 * Själva utskicket gör anroparen. Den här filen skickar inget och kopierar inga bilagor.
 */

function flow_notiser_products(): array
{
    return [
        'laddbox' => 'Elbilsladdare',
        'batteri' => 'Batteri',
        'sol' => 'Solceller',
        'service' => 'Service',
    ];
}

function flow_notiser_companies(): array
{
    // Kundens bolag (krok notiser_bolag). Utan krok inga bolagskort.
    $hook = function_exists('flow_ext_template') ? flow_ext_template('notiser_bolag') : null;
    $list = is_callable($hook) ? $hook() : [];

    return is_array($list) ? $list : [];
}

/** Filterchips. Sol heter Solpaneler här, kortnamnet på korten är oförändrat. */
function flow_notiser_product_filters(): array
{
    return [
        'sol' => 'Solpaneler',
        'batteri' => 'Batteri',
        'laddbox' => 'Elbilsladdare',
        'service' => 'Service',
    ];
}

function flow_notiser_plain(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = (string) preg_replace('/<\/div>/i', "\n", $text);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
    $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text);
}

function flow_notiser_zone(): DateTimeZone
{
    return new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm');
}

function flow_notiser_moment(string $raw): ?DateTimeImmutable
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $tz = flow_notiser_zone();
    if (preg_match('/(?:Z|[+\-]\d{2}:?\d{2})$/', $raw) === 1) {
        try {
            return (new DateTimeImmutable($raw))->setTimezone($tz);
        } catch (Exception) {
            return null;
        }
    }
    $parsed = function_exists('flow_parse_datetime') ? flow_parse_datetime($raw) : null;
    if (is_string($parsed) && $parsed !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $parsed, $tz);
        if ($dt instanceof DateTimeImmutable) {
            return $dt;
        }
    }
    try {
        return new DateTimeImmutable($raw, $tz);
    } catch (Exception) {
        return null;
    }
}

function flow_notiser_stamp(?DateTimeImmutable $dt): string
{
    return $dt instanceof DateTimeImmutable ? $dt->setTimezone(flow_notiser_zone())->format('Y-m-d H:i') : '';
}

/** Tar bort adresser ur en felorsak innan den sparas eller visas. */
function flow_notiser_safe_why(string $why): string
{
    $why = trim((string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $why));
    $why = trim((string) preg_replace('/\s+/u', ' ', $why));
    if (strlen($why) > 180) {
        $why = substr($why, 0, 180);
    }
    return $why;
}

/** @return array<string, string> nyckel => texten som ligger i settings eller sådden, innan Filial-ifyllnaden */
function flow_notiser_stored_templates(): array
{
    $seed = function_exists('flow_auto_quote_seed') ? flow_auto_quote_seed() : [];
    $stored = [];
    $d = function_exists('flow_inkorg_json_file') ? flow_inkorg_json_file('settings.json') : null;
    if (is_array($d) && is_array($d['quote_templates'] ?? null)) {
        $stored = $d['quote_templates'];
    }
    $out = [];
    foreach ($seed as $key => $seedText) {
        $out[(string) $key] = array_key_exists($key, $stored) ? (string) $stored[$key] : (string) $seedText;
    }
    return $out;
}

function flow_notiser_mail_sender(string $email, string $name): array
{
    $email = function_exists('flow_norm_email') ? flow_norm_email($email) : strtolower(trim($email));
    $name = trim($name);
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['label' => '', 'problem' => 'avsändare saknas'];
    }
    $staff = function_exists('flow_gp_staff_emails') ? flow_gp_staff_emails() : [];
    $domainOk = in_array((string) substr(strrchr($email, '@') ?: '', 1), flow_company_domains(), true)
        || isset($staff[$email]);
    if (!$domainOk) {
        return ['label' => '', 'problem' => 'fel avsändare'];
    }
    return ['label' => ($name !== '' ? $name . ' · ' : '') . $email, 'problem' => ''];
}

function flow_notiser_sms_sender(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['label' => '', 'problem' => 'avsändare saknas'];
    }
    $cfg = function_exists('flow_suresms_config') ? flow_suresms_config() : [];
    $secret = trim((string) ($cfg['password'] ?? ''));
    if ($secret !== '' && hash_equals($secret, $raw)) {
        return ['label' => '', 'problem' => 'fel avsändare'];
    }
    $phone = preg_match('/^\+?[0-9][0-9 \-]{5,18}$/', $raw) === 1;
    $alpha = preg_match('/^[A-Za-zÅÄÖåäö0-9][A-Za-zÅÄÖåäö0-9 .]{0,14}$/u', $raw) === 1;
    if (!$phone && !$alpha) {
        return ['label' => '', 'problem' => 'fel avsändare'];
    }
    return ['label' => $raw, 'problem' => ''];
}

function flow_notiser_sms_config_from(string $company): string
{
    $cfg = function_exists('flow_suresms_config') ? flow_suresms_config() : [];
    $key = $company === 'branch' ? 'from_branch' : 'from';
    if (!array_key_exists($key, $cfg)) {
        return '';
    }
    return trim((string) $cfg[$key]);
}

function flow_notiser_bytes_label(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', ' ') . ' kB';
    }
    return number_format($bytes / 1048576, 1, ',', ' ') . ' MB';
}

/**
 * Bilaga från filen utskicket läser. Ingen kopia.
 *
 * @return array{key:string,name:string,bytes:int,missing:bool,href:string}
 */
function flow_notiser_asset_path(string $key): string
{
    if (!str_starts_with($key, 'team_') && function_exists('flow_auto_pdf_path')) {
        return flow_auto_pdf_path($key);
    }
    if (function_exists('flow_auto_asset_file')) {
        return flow_auto_asset_file($key);
    }

    return flow_notiser_disk_path($key);
}

function flow_notiser_asset(string $key, string $name): array
{
    $sqlBytes = flow_notiser_quote_pdf_bytes($key);
    if (is_string($sqlBytes)) {
        return [
            'key' => $key,
            'name' => $name,
            'bytes' => strlen($sqlBytes),
            'missing' => $sqlBytes === '',
            'href' => $sqlBytes === '' ? '' : flow_url('index.php?p=notiser&fil=' . rawurlencode($key)),
        ];
    }
    $path = flow_notiser_asset_path($key);
    $exists = $path !== '' && is_file($path);
    $bytes = $exists ? (int) filesize($path) : 0;
    $emptyImage = str_starts_with($key, 'team_') && $bytes <= 0;
    $missing = !$exists || $emptyImage;
    return [
        'key' => $key,
        'name' => $name,
        'bytes' => $bytes,
        'missing' => $missing,
        'href' => $missing ? '' : flow_url('index.php?p=notiser&fil=' . rawurlencode($key)),
    ];
}

/** Kända bilagor. Används när inkorg_auto inte är laddad (filhämtning). */
function flow_notiser_known_file_keys(): array
{
    $keys = flow_notiser_filer('keys');

    return is_array($keys) ? $keys : [];
}

/** Del av kundens krok notiser_filer (keys, disk_name, disk_path), eller null när kunden saknar kroken eller delen. */
function flow_notiser_filer(string $part, mixed ...$args): mixed
{
    $hook = function_exists('flow_ext_template') ? flow_ext_template('notiser_filer') : null;

    return is_callable($hook) ? $hook($part, ...$args) : null;
}

function flow_notiser_disk_name(string $key): string
{
    $name = flow_notiser_filer('disk_name', $key);

    return is_string($name) ? $name : 'offert.pdf';
}

/** Samma sökväg som utskicket, utan att ladda inkorg_auto. */
function flow_notiser_disk_path(string $key): string
{
    $root = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__);
    $dir = function_exists('flow_data_dir') ? flow_data_dir() : $root . '/data';
    $own = flow_notiser_filer('disk_path', $key, $root, $dir);
    if (is_string($own)) {
        return $own;
    }
    $safe = preg_replace('/[^a-z_]/', '', $key) ?? '';

    return $dir . '/inkorg/offert/' . $safe . '.pdf';
}

function flow_notiser_file_key(string $key): string
{
    $key = trim($key);
    if ($key === '') {
        return '';
    }
    $known = function_exists('flow_auto_asset_keys') ? flow_auto_asset_keys() : flow_notiser_known_file_keys();
    if (!in_array($key, $known, true)) {
        return '';
    }

    return $key;
}

function flow_notiser_file_miss(): void
{
    if (!headers_sent()) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
    }
    echo "Bilagan finns inte.\n";
}

function flow_notiser_file_emit(string $key, string $bytes): void
{
    $name = flow_notiser_pdf_filename($key, $bytes);
    if ($name === '') {
        $name = str_starts_with($key, 'team_')
            ? flow_notiser_disk_name($key)
            : (function_exists('flow_auto_pdf_name') ? flow_auto_pdf_name($key) : flow_notiser_disk_name($key));
    }
    $type = str_ends_with(strtolower($name), '.jpg') ? 'image/jpeg' : 'application/pdf';
    if (!headers_sent()) {
        header('Content-Type: ' . $type);
        header('Content-Length: ' . (string) strlen($bytes));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
    }
    echo $bytes;
}

function flow_notiser_send_file(string $key): void
{
    try {
        $key = flow_notiser_file_key($key);
        if ($key === '') {
            flow_notiser_file_miss();

            return;
        }
        $sqlBytes = flow_notiser_quote_pdf_bytes($key);
        if (is_string($sqlBytes) && $sqlBytes !== '') {
            flow_notiser_file_emit($key, $sqlBytes);

            return;
        }
        $path = flow_notiser_asset_path($key);
        if ($path === '' || !is_file($path)) {
            $fallback = flow_notiser_disk_path($key);
            $bundled = function_exists('flow_auto_bundled_pdf') ? flow_auto_bundled_pdf($key) : '';
            if ($fallback !== '' && $fallback !== $bundled) {
                $path = $fallback;
            }
        }
        $size = $path !== '' && is_file($path) ? (int) filesize($path) : 0;
        $emptyImage = str_starts_with($key, 'team_') && $size <= 0;
        if ($path === '' || !is_file($path) || $emptyImage) {
            flow_notiser_file_miss();

            return;
        }
        $name = flow_notiser_pdf_filename($key, (string) file_get_contents($path));
        if ($name === '') {
            $name = str_starts_with($key, 'team_')
                ? flow_notiser_disk_name($key)
                : (function_exists('flow_auto_pdf_name') ? flow_auto_pdf_name($key) : flow_notiser_disk_name($key));
        }
        $type = str_ends_with(strtolower($name), '.jpg') ? 'image/jpeg' : 'application/pdf';
        if (!headers_sent()) {
            header('Content-Type: ' . $type);
            header('Content-Length: ' . (string) $size);
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
        }
        readfile($path);
    } catch (Throwable $e) {
        error_log('notiser file ' . $e::class);
        flow_notiser_file_miss();
    }
}

function flow_notiser_blank(string $id, string $name, string $channel, string $company, string $product, string $stage): array
{
    $companies = flow_notiser_companies();
    $products = flow_notiser_products();
    return [
        'id' => $id,
        'name' => $name,
        'channel' => $channel,
        'company' => $company,
        'company_label' => $companies[$company] ?? '',
        'product' => $product,
        'product_label' => $products[$product] ?? '',
        'stage' => $stage,
        'trigger' => '',
        'sender' => '',
        'body' => '',
        'source' => '',
        'edit' => '',
        'attachments' => [],
        'problems' => [],
        'last_used' => '',
        'sends_30d' => 0,
        'status' => 'Av',
        'problem' => '',
    ];
}

function flow_notiser_quote_rows(): array
{
    if (!function_exists('flow_auto_quote_seed') || !function_exists('flow_auto_settings')) {
        return [];
    }
    $set = flow_auto_settings();
    $used = (array) ($set['templates'] ?? []);
    $stored = flow_notiser_stored_templates();
    $rows = [];
    foreach (flow_auto_quote_seed() as $key => $unused) {
        $key = (string) $key;
        $parts = explode('_', $key, 2);
        $offer = (string) ($parts[0] ?? '');
        $company = (string) ($parts[1] ?? '');
        if ($offer === '' || $company === '') {
            continue;
        }
        $raw = trim((string) ($used[$key] ?? ''));
        $storedRaw = trim((string) ($stored[$key] ?? ''));
        if ($key === 'sol_hq' && function_exists('flow_auto_sol_hq_placeholder') && flow_auto_sol_hq_placeholder($raw)) {
            $rows[] = flow_notiser_quote_row($key, $offer, $company, '', 'mall saknas', 'quote_templates.' . $key, 'redigeras här');
            continue;
        }
        if ($key === 'sol_hq' && function_exists('flow_auto_sol_hq_uses_sent_mall') && flow_auto_sol_hq_uses_sent_mall($raw)) {
            $rows[] = flow_notiser_sol_mall_row('kopt', $company);
            $rows[] = flow_notiser_sol_mall_row('eget', $company);
            continue;
        }
        $filled = $storedRaw === '' && $raw !== '' && str_ends_with($key, '_branch');
        $source = $filled
            ? 'flow_auto_branch_template (samma ifyllnad som utskicket när mallen är tom)'
            : 'inkorg/settings.json quote_templates.' . $key;
        $edit = 'redigeras här';
        $problem = $raw === '' ? 'mall saknas' : '';
        $rows[] = flow_notiser_quote_row($key, $offer, $company, $raw, $problem, $source, $edit);
    }
    return $rows;
}

function flow_notiser_sol_mall_row(string $variant, string $company): array
{
    $hello = 'Hej,';
    $html = function_exists('flow_offert_mall_body') ? flow_offert_mall_body($variant, $hello) : '';
    $row = flow_notiser_quote_row(
        'sol_hq_' . $variant,
        'sol',
        $company,
        flow_notiser_plain($html),
        $html === '' ? 'mall saknas' : '',
        'flow_offert_mall_body',
        'redigeras här'
    );
    // Kortets id, namn, trigger och medalj är kundens (krok notiser_sol_rad). Utan krok behåller raden kärnans id.
    $hook = function_exists('flow_ext_template') ? flow_ext_template('notiser_sol_rad') : null;

    return is_callable($hook) ? $hook($variant, $row) : $row;
}

function flow_notiser_quote_row(string $key, string $offer, string $company, string $body, string $problem, string $source, string $edit): array
{
    $products = flow_notiser_products();
    $companies = flow_notiser_companies();
    $productLabel = $products[$offer] ?? $offer;
    $companyLabel = $companies[$company] ?? $company;
    $email = function_exists('flow_gp_owner_email') ? flow_gp_owner_email($offer, $company) : '';
    $name = function_exists('flow_auto_from_name') ? flow_auto_from_name($offer, $company) : '';
    // Offertkedjan styrs av avsändarcellen. Notisraden får inte bli ägarlös: saknas avsändare visas påminnelseägaren ur matrisen.
    if ($email === '' && function_exists('flow_lead_reminder_owner')) {
        [$ownerId, $ownerName] = flow_lead_reminder_owner($offer, $company);
        if ($ownerId !== '') {
            if (function_exists('flow_resp_person_email')) {
                $email = flow_resp_person_email($ownerId, $company);
            }
            if ($email === '' && $ownerName !== '' && function_exists('flow_gp_person_email')) {
                $email = flow_gp_person_email($ownerName, $company);
            }
            if ($ownerName !== '') {
                $name = $ownerName . ', ' . flow_company_name($company);
            }
        }
    }
    $kimOffer = $company === 'branch' && in_array($offer, ['batteri', 'laddbox'], true);
    $branchKimSender = $company === 'branch' && $email !== '' && strcasecmp($email, flow_company_sender_email('branch')) === 0;
    $sender = flow_notiser_mail_sender($email, $name);
    $row = flow_notiser_blank('offert-' . $offer . '-' . $company, 'Offert ' . $productLabel . ' ' . $companyLabel, 'mail', $company, $offer, 'Offert');
    $row['body'] = $body;
    $row['source'] = $source;
    $row['edit'] = $edit;
    $row['sender'] = $sender['label'];
    $problems = [];
    if ($problem !== '') {
        $problems[] = $problem;
    }
    if ($sender['problem'] !== '') {
        $problems[] = $sender['problem'];
    } elseif (!$branchKimSender && (!function_exists('flow_gp_mail_on') || !flow_gp_mail_on())) {
        $problems[] = 'avsändare avstängd';
    }
    if ($company === 'branch' && !$branchKimSender && function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live('branch')) {
        $problems[] = 'flödet skickar inte';
    }
    $pdfKey = str_starts_with($key, 'sol_hq_') ? 'sol_hq' : $key;
    $pdfName = function_exists('flow_auto_pdf_name') ? flow_auto_pdf_name($pdfKey) : 'offert.pdf';
    $loaded = flow_notiser_quote_pdf_load($pdfKey);
    // Utskick 29c: det sparade namnet, samma som i mejlet (flow_offert_mall_standard_pdf_namn).
    if ($loaded['name'] !== '') {
        $pdfName = flow_filnamn_utf8($loaded['name']);
    }
    if (function_exists('flow_auto_asset_keys') && in_array($pdfKey, flow_auto_asset_keys(), true)) {
        $pdf = flow_notiser_asset($pdfKey, $pdfName);
        $row['attachments'][] = $pdf;
        if ($pdf['missing']) {
            $problems[] = 'bilaga saknas';
        }
    }
    $teamKey = 'team_' . ($company === 'branch' ? 'branch' : 'hq');
    $solHtml = str_contains($source, 'flow_offert_mall_body');
    if (!$solHtml && function_exists('flow_auto_team_image_ok') && flow_auto_team_image_ok($company)) {
        $row['attachments'][] = flow_notiser_asset($teamKey, function_exists('flow_offert_mall_team_namn') ? flow_offert_mall_team_namn($key, $company) : ($key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team-hq.jpg'));
    }
    $live = $company !== 'branch' || (function_exists('flow_inkorg_company_live') && flow_inkorg_company_live('branch'));
    $base = 'Köpintresse ' . $productLabel . ', bolag ' . $companyLabel . '. inbox.send_quote och automatisk offert. Kräver offert-PDF';
    // Kundens triggertext (krok notiser_offert_trigger, Flow: Kim och Filial). Utan krok den neutrala.
    $hook = function_exists('flow_ext_template') ? flow_ext_template('notiser_offert_trigger') : null;
    $row['trigger'] = is_callable($hook) ? (string) $hook($offer, $company, $base, $kimOffer, $live) : $base . ' och personens brevlåda.';
    $row['problems'] = array_values(array_unique($problems));
    return $row;
}

function flow_notiser_sample_booking(string $company, string $job): array
{
    return [
        'id' => 0,
        'customer_name' => '',
        'company' => $company,
        'job_type' => $job,
        'starts_at' => '2026-06-02 09:00:00',
        'ends_at' => '2026-06-02 11:00:00',
        'status' => 'booked',
    ];
}

function flow_notiser_booking_rows(): array
{
    $rows = [];
    // Bokningsmallarna (Huvudkontor/Filial, elbilsladdare, batteri, sol) är Flows: bara kunder med markören `notiser_bokning_rader` ser dem.
    if (!function_exists('flow_ext_template') || flow_ext_template('notiser_bokning_rader') === null) {
        return $rows;
    }
    foreach (flow_notiser_companies() as $company => $companyLabel) {
        foreach (flow_notiser_products() as $job => $productLabel) {
            $sample = flow_notiser_sample_booking($company, $job);
            $rows[] = flow_notiser_confirm_mail_row($sample, $company, $companyLabel, $job, $productLabel);
            $rows[] = flow_notiser_confirm_sms_row($sample, $company, $companyLabel, $job, $productLabel);
        }
        $rows[] = flow_notiser_move_mail_row($company, $companyLabel);
    }
    return $rows;
}

function flow_notiser_move_notice_id(array $row): string
{
    $company = function_exists('flow_notiser_booking_company') ? flow_notiser_booking_company($row) : flow_company_fallback();

    return 'flytt-' . ($company === 'branch' ? 'branch' : 'hq');
}

function flow_notiser_move_mail_row(string $company, string $companyLabel): array
{
    $id = 'flytt-' . ($company === 'branch' ? 'branch' : 'hq');
    $sample = flow_notiser_sample_booking($company, 'laddbox');
    $letter = function_exists('flow_email_move_letter') ? flow_email_move_letter() : '';
    $text = flow_notiser_text($id, $letter);
    $from = function_exists('flow_booking_confirm_mail_from') ? flow_booking_confirm_mail_from($sample) : null;
    if ($from === null || $from === '') {
        $from = function_exists('flow_system_mail_address') ? flow_system_mail_address($company) : '';
    }
    $fromName = function_exists('flow_system_mail_from_name') ? flow_system_mail_from_name($company) : $companyLabel;
    $sender = flow_notiser_mail_sender((string) $from, $fromName);
    $row = flow_notiser_blank($id, 'Flyttad tid ' . $companyLabel, 'mail', $company, '', 'Bokning');
    $row['body'] = $text;
    $row['sender'] = $sender['label'];
    $row['source'] = 'flow_email_move_text';
    $row['edit'] = 'redigeras här';
    $row['trigger'] = 'Personal flyttar en kundbokning i kalendern efter att bekräftelsen gått, bolag ' . $companyLabel
        . '. Sparningen skriver bara en väntande post. Samma sms-cron som skickar bekräftelserna (varannan timme) tar sluttiden.'
        . ' Flera flyttar mellan körningarna blir ett mejl. Tillbaka till senast meddelad tid skickar inget.'
        . ' Samma avsändare och samma tråd som bekräftelsen. Kräver BOOKING_MOVE_MAIL, av som standard.'
        . ' {hello} och {nar} fylls i vid utskicket.';
    if ($sender['problem'] !== '') {
        $row['problems'][] = $sender['problem'];
    }
    if ($row['body'] === '') {
        $row['problems'][] = 'mall saknas';
    }

    return $row;
}

function flow_notiser_confirm_mail_row(array $sample, string $company, string $companyLabel, string $job, string $productLabel): array
{
    $letter = match ($job) {
        'laddbox' => function_exists('flow_email_laddbox_letter') ? flow_email_laddbox_letter() : '',
        'batteri' => function_exists('flow_email_batteri_letter') ? flow_email_batteri_letter() : '',
        'sol' => function_exists('flow_email_sol_letter') ? flow_email_sol_letter() : '',
        default => function_exists('flow_email_service_letter') ? flow_email_service_letter() : 'Bokad tid: {nar}.',
    };
    $text = flow_notiser_text('bekraft-' . $job . '-' . $company, $letter);
    $from = function_exists('flow_booking_confirm_mail_from') ? flow_booking_confirm_mail_from($sample) : null;
    if ($from === null || $from === '') {
        $from = function_exists('flow_system_mail_address') ? flow_system_mail_address($company) : '';
    }
    $fromName = function_exists('flow_system_mail_from_name') ? flow_system_mail_from_name($company) : $companyLabel;
    $sender = flow_notiser_mail_sender((string) $from, $fromName);
    $dedicated = in_array($job, ['laddbox', 'batteri', 'sol'], true);
    $row = flow_notiser_blank('bekraft-' . $job . '-' . $company, 'Bekräftelse ' . $productLabel . ' ' . $companyLabel, 'mail', $company, $job, 'Bokning');
    $row['body'] = $text;
    $row['sender'] = $sender['label'];
    $row['source'] = $dedicated ? 'flow_email_' . $job . '_text' : 'flow_email_text';
    $row['edit'] = 'redigeras här';
    $row['trigger'] = 'Bokning ' . $productLabel . ', bolag ' . $companyLabel
        . '. Mejl en gång när bokningen varit orörd minst två timmar (sms-cron / flow_booking_notify_customer).'
        . ' {hello} och {nar} fylls i vid utskicket.';
    if (!$dedicated) {
        $row['trigger'] .= ' Ingen egen servicemall: utskicket använder den gemensamma bokningstexten.';
    }
    if ($sender['problem'] !== '') {
        $row['problems'][] = $sender['problem'];
    }
    if ($row['body'] === '') {
        $row['problems'][] = 'mall saknas';
    }
    return $row;
}

function flow_notiser_confirm_sms_row(array $sample, string $company, string $companyLabel, string $job, string $productLabel): array
{
    $skip = function_exists('flow_booking_confirm_skips_sms') && flow_booking_confirm_skips_sms($sample);
    $letter = function_exists('flow_sms_letter') ? flow_sms_letter() : '{brand} kommer imorgon{klocka}.';
    $text = flow_notiser_text('sms-' . $job . '-' . $company, $letter);
    $override = function_exists('flow_booking_confirm_sms_from') ? (string) (flow_booking_confirm_sms_from($sample) ?? '') : '';
    $from = $override !== '' ? $override : flow_notiser_sms_config_from($company);
    $sender = $skip ? ['label' => '', 'problem' => ''] : flow_notiser_sms_sender($from);
    $row = flow_notiser_blank('sms-' . $job . '-' . $company, 'SMS ' . $productLabel . ' ' . $companyLabel, 'sms', $company, $job, 'Bokning');
    $row['body'] = $skip ? '' : $text;
    $row['sender'] = $sender['label'];
    $row['source'] = 'flow_sms_text';
    $row['edit'] = 'redigeras här';
    $row['trigger'] = 'Bokning ' . $productLabel . ', bolag ' . $companyLabel
        . '. SMS «kommer imorgon» när starten ligger inom 18 timmar (sms-cron / flow_sms_tick).'
        . ' {brand} och {klocka} fylls i vid utskicket.';
    if (!in_array($job, ['laddbox', 'batteri', 'sol'], true)) {
        $row['trigger'] .= ' Skickas inte. Bara batteri, solceller och laddbox får SMS. Service och Outlook-möten utan den taggen hoppas över.';
    }
    $row['editable'] = !$skip;
    if ($skip) {
        $row['problems'][] = 'mall saknas';
        $row['trigger'] = 'Filial och solceller: flow_booking_confirm_skips_sms hoppar över SMS. Ingen mall skickas.';
    } elseif ($sender['problem'] !== '') {
        $row['problems'][] = $sender['problem'];
    }
    if (!$skip && $text === '') {
        $row['problems'][] = 'mall saknas';
    }
    return $row;
}

function flow_notiser_rules_row(): array
{
    $text = function_exists('flow_auto_svarsregler_text') ? flow_auto_svarsregler_text() : '';
    $row = flow_notiser_blank('svarsregler', 'Svarsregler för kort svar i offerten', 'mail', '', '', 'Offert');
    $row['body'] = $text;
    $row['source'] = 'config/svarsregler.php';
    $row['edit'] = 'redigeras här';
    $row['sender'] = 'Samma avsändare som offertmallen';
    $row['trigger'] = 'När kunden ställt en fråga läggs ett kort svar ovanför offertmallen. Reglerna är den text koden läser. De skickas inte som ett eget mejl.';
    if ($text === '') {
        $row['problems'][] = 'mall saknas';
    }
    return [$row];
}

function flow_notiser_rows(): array
{
    $rows = array_merge(flow_notiser_quote_rows(), flow_notiser_rules_row(), flow_notiser_booking_rows());
    // Den öppna demons påminnelsemallar. Bara när demon är aktiv: andra kunder får exakt samma rader som förut.
    if (flow_demo_notiser_active()) {
        $rows = array_merge($rows, flow_demo_notiser_rows());
    }
    return $rows;
}

/** Offertmall och svarsregler. Bokningsbekräftelse, SMS och flytt hör hemma på Påminnelser. */
function flow_notiser_is_offer_card(array $row): bool
{
    $id = (string) ($row['id'] ?? '');
    if ($id === 'svarsregler' || str_starts_with($id, 'offert-')) {
        return true;
    }

    return (string) ($row['stage'] ?? '') === 'Offert';
}

/** Huvudkontors offertmall har ingen fast brevlåda på kortet. Ägaren väljs vid utskick. */
function flow_notiser_owner_offer(array $row): bool
{
    return (string) ($row['company'] ?? '') === 'hq'
        && str_starts_with((string) ($row['id'] ?? ''), 'offert-');
}

/**
 * graph 0 utan annan orsak är en falsk status på ägarmallen.
 * Skickat-läsning eller en uppslagning som inte träffar ägarens brevlåda
 * ska inte räknas som att utskicket misslyckades.
 */
function flow_notiser_false_graph_failure(string $text): bool
{
    $low = mb_strtolower(trim($text));
    if (!str_contains($low, 'graph 0')) {
        return false;
    }
    $rest = str_replace(
        [
            'senaste utskicket misslyckades',
            'kunde inte läsa skickat',
            'utskicket misslyckades',
            '(graph 0)',
            'graph 0',
        ],
        '',
        $low
    );
    $rest = trim((string) preg_replace('/[\s:()·.,]+/u', '', $rest));

    return $rest === '';
}

/** @param array<string, mixed> $row */
function flow_notiser_relax_owner_status(array $row): array
{
    if (!flow_notiser_owner_offer($row)) {
        return $row;
    }
    $problems = [];
    foreach ((array) ($row['problems'] ?? []) as $problem) {
        $problem = (string) $problem;
        if ($problem === 'avsändare saknas' || $problem === 'avsändare avstängd') {
            continue;
        }
        if (flow_notiser_false_graph_failure($problem)) {
            continue;
        }
        $problems[] = $problem;
    }
    $row['problems'] = array_values($problems);
    $row['problem'] = implode(' · ', $problems);
    if (trim((string) ($row['sender'] ?? '')) === '') {
        $row['sender'] = 'enligt ägare';
    }
    $enabled = !array_key_exists('enabled', $row) || !empty($row['enabled']);
    $row['enabled'] = $enabled;
    if (!$enabled) {
        $row['status'] = 'Av';
    } elseif ($problems !== []) {
        $row['status'] = 'Problem';
    } else {
        $row['status'] = 'Aktiv';
    }

    return $row;
}

function flow_notiser_cut(): DateTimeImmutable
{
    return (new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->modify('-30 days');
}

/** @return array<string, list<array{at:DateTimeImmutable,ok:bool,test:bool,why:string}>> */
function flow_notiser_events(): array
{
    $events = [];
    $add = static function (string $id, ?DateTimeImmutable $at, bool $ok, bool $test = false, string $why = '') use (&$events): void {
        if ($id === '' || !$at instanceof DateTimeImmutable) {
            return;
        }
        $events[$id][] = ['at' => $at, 'ok' => $ok, 'test' => $test, 'why' => $why];
    };
    if (flow_notiser_view_is_light()) {
        // Sidan summerar sparade rader. Den läser inte mejl, SMS-payload eller kalenderloggen.
        flow_notiser_history_read($add);
        flow_notiser_logged_events($add);
    } else {
        flow_notiser_quote_events($add);
        flow_notiser_logged_events($add);
        flow_notiser_booking_events($add);
    }
    return $events;
}

/** Inloggad sidvisning. Tick, migrate, CLI och en skickning får skapa och läsa historik. */
function flow_notiser_view_is_light(): bool
{
    if (function_exists('flow_shell_wants_partial') && flow_shell_wants_partial()) {
        return true;
    }

    return function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl();
}

/**
 * Offer och lead från ärendets mejl, nyast först.
 * Inkorgen sätter trådens labels från sista meddelandet. Efter ett utskick är det
 * den utgående kopian, och den har varken offer eller lead.
 *
 * @return array{offer:string,lead:string}
 */
function flow_notiser_thread_face(array $thread): array
{
    $offer = '';
    $lead = '';
    $messages = array_reverse((array) ($thread['messages'] ?? []));
    $messages[] = ['labels' => (array) ($thread['labels'] ?? [])];
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        $labels = (array) ($message['labels'] ?? []);
        if ($offer === '') {
            $offer = trim((string) ($labels['offer'] ?? ''));
        }
        if ($lead === '') {
            $lead = trim((string) ($labels['lead'] ?? ''));
        }
        if ($offer !== '' && $lead !== '') {
            break;
        }
    }
    return ['offer' => $offer, 'lead' => $lead];
}

/** Självtest och testinlämning räknas inte som kundutskick. */
function flow_notiser_thread_is_test(array $thread): bool
{
    if (str_starts_with((string) ($thread['id'] ?? ''), 'autotest-')) {
        return true;
    }
    if (function_exists('flow_thread_counts_as_production_lead') && !flow_thread_counts_as_production_lead($thread)) {
        return true;
    }
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        if (!empty($message['test']) || !empty($message['is_test']) || !empty($message['labels']['is_test'])) {
            return true;
        }
    }
    return false;
}

function flow_notiser_quote_events(callable $add): void
{
    if (flow_notiser_view_is_light()) {
        return;
    }
    $GLOBALS['_FLOW_NOTIS_HEAVY'] = (int) ($GLOBALS['_FLOW_NOTIS_HEAVY'] ?? 0) + 1;
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : ['templates' => []];
    $solSplit = function_exists('flow_auto_sol_hq_uses_sent_mall')
        && flow_auto_sol_hq_uses_sent_mall(trim((string) (($set['templates']['sol_hq'] ?? ''))));
    if (function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
        flow_notiser_quote_events_sql($add, $solSplit);
    } else {
        flow_notiser_quote_events_threads($add, $solSplit);
    }
    flow_notiser_inbox_sent_events($add, $solSplit);
    if (function_exists('flow_offer_branch_sent_rows')) {
        foreach (flow_offer_branch_sent_rows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $product = (string) ($row['product'] ?? '');
            $at = flow_notiser_moment((string) ($row['at'] ?? ''));
            if (!$at instanceof DateTimeImmutable) {
                $at = flow_notiser_moment((string) ($row['date'] ?? ''));
            }
            $add(flow_notiser_quote_event_id($product, 'branch', '', false), $at, true, false, '');
        }
    }
}

/**
 * JSON-läge. Läser filerna direkt.
 * flow_inkorg_threads() tar SQL så fort en PDO finns, även när inkorg_storage är json,
 * och då syns inte anteckningarna i threads.json.
 */
function flow_notiser_quote_events_threads(callable $add, bool $solSplit): void
{
    if (!function_exists('flow_inkorg_json_messages') || !function_exists('flow_inkorg_json_threads')) {
        return;
    }
    try {
        $meta = flow_inkorg_json_threads();
        $by = [];
        foreach (flow_inkorg_json_messages() as $message) {
            if (!is_array($message)) {
                continue;
            }
            $tid = (string) ($message['thread_id'] ?? $message['id'] ?? '');
            if ($tid !== '') {
                $by[$tid][] = $message;
            }
        }
        $ids = array_unique(array_merge(array_keys($meta), array_keys($by)));
        foreach ($ids as $tid) {
            $msgs = $by[$tid] ?? [];
            $one = (array) ($meta[$tid] ?? []);
            $thread = function_exists('flow_inkorg_thread_row')
                ? flow_inkorg_thread_row((string) $tid, $msgs, $one)
                : $one + ['id' => (string) $tid, 'messages' => $msgs, 'drafts' => (array) ($one['drafts'] ?? [])];
            flow_notiser_quote_events_on_thread($thread, $add, $solSplit);
        }
    } catch (Throwable) {
    }
}

/**
 * SQL-läge läser inte hela mejlboxen. Bara trådar med offertmärke eller
 * anteckning, plus mejl som är anteckningar eller har en offertbilaga.
 */
function flow_notiser_quote_events_sql(callable $add, bool $solSplit): void
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        flow_notiser_quote_events_threads($add, $solSplit);
        return;
    }
    try {
        $pdo = $store->pdo();
    } catch (Throwable) {
        return;
    }
    $companies = [];
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        foreach (flow_inbox_threads($pdo)->idCompanyRows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $companies[(string) ($row['id'] ?? '')] = (string) ($row['company'] ?? '');
        }
    } catch (Throwable) {
    }
    $threads = [];
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        foreach (flow_inbox_threads($pdo)->threadsWithQuoteMark() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $decoded = json_decode((string) ($row['row_json'] ?? ''), true);
            if (!is_array($decoded)) {
                continue;
            }
            $tid = (string) ($row['id'] ?? '');
            if ($tid === '') {
                continue;
            }
            $decoded['id'] = $tid;
            $threads[$tid] = flow_notiser_thread_with_company($decoded, (string) ($companies[$tid] ?? ''));
        }
    } catch (Throwable) {
    }
    $byMessage = [];
    try {
        if (!function_exists('flow_inbox_messages')) {
            require_once __DIR__ . '/Inbox/Repository/MessageRepository.php';
        }
        foreach (flow_inbox_messages($pdo)->quoteAndNoteRows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $decoded = json_decode((string) ($row['row_json'] ?? ''), true);
            $tid = (string) ($row['thread_id'] ?? '');
            if ($tid === '' || !is_array($decoded)) {
                continue;
            }
            $byMessage[$tid][] = $decoded;
            if (!isset($threads[$tid])) {
                $threads[$tid] = flow_notiser_thread_with_company(['id' => $tid, 'drafts' => []], (string) ($companies[$tid] ?? ''));
            }
        }
    } catch (Throwable) {
    }
    $solNeed = [];
    foreach ($threads as $tid => $thread) {
        $blob = json_encode($thread, JSON_UNESCAPED_UNICODE);
        if (is_string($blob) && (str_contains($blob, 'Solceller') || str_contains($blob, '"sol"'))) {
            $solNeed[] = (string) $tid;
        }
    }
    if ($solNeed !== []) {
        try {
            foreach ($store->messagesForThreads($solNeed) as $tid => $msgs) {
                if (!isset($threads[$tid]) || !is_array($msgs)) {
                    continue;
                }
                $have = (array) ($threads[$tid]['messages'] ?? []);
                $threads[$tid]['messages'] = array_merge($have, $msgs);
            }
        } catch (Throwable) {
        }
    }
    foreach ($threads as $tid => $thread) {
        $extra = $byMessage[$tid] ?? [];
        if ($extra !== []) {
            $thread['messages'] = array_merge((array) ($thread['messages'] ?? []), $extra);
        }
        flow_notiser_quote_events_on_thread($thread, $add, $solSplit);
    }
}

/** @param array<string, mixed> $thread */
function flow_notiser_thread_with_company(array $thread, string $company): array
{
    if ($company === 'branch') {
        $company = 'branch';
    }
    if (in_array($company, flow_company_scan_ids(), true)) {
        $thread['brand'] = $company;
        $thread['company'] = $company;
    }
    return $thread;
}

/** @return list<string> */
function flow_notiser_quote_event_ids(string $offer, string $company, string $lead, bool $solSplit): array
{
    $id = flow_notiser_quote_event_id($offer, $company, $lead, $solSplit);

    return $id === '' ? [] : [$id];
}

/** Lead bara när den står på ärendet eller märket. Ingen gissning mellan mall A och B. */
function flow_notiser_known_lead(array $meta, array $mark): string
{
    $labels = (array) ($meta['labels'] ?? []);
    $lead = trim((string) ($labels['lead'] ?? ''));
    if ($lead === 'kopt' || $lead === 'eget') {
        return $lead;
    }
    $variant = strtolower(trim((string) ($mark['variant'] ?? $mark['mall'] ?? '')));
    return match ($variant) {
        'kopt', 'a' => 'kopt',
        'eget', 'b' => 'eget',
        default => '',
    };
}

/** Nyckel laddbox_hq när texten innehåller den mallens PDF-namn. */
function flow_notiser_pdf_key(string $blob): string
{
    if ($blob === '' || !function_exists('flow_auto_pdf_name') || !function_exists('flow_auto_quote_seed')) {
        return '';
    }
    foreach (array_keys(flow_auto_quote_seed()) as $key) {
        $key = (string) $key;
        $name = flow_auto_pdf_name($key);
        if ($name !== '' && $name !== 'Solceller-offert.pdf' && str_contains($blob, $name)) {
            return $key;
        }
    }
    return '';
}

function flow_notiser_message_is_note(array $message): bool
{
    if (!empty($message['internal_note']) || (string) ($message['kind'] ?? '') === 'note') {
        return true;
    }
    return (string) ($message['hs_thread_type'] ?? '') === 'note';
}

/** @param array<string, mixed> $message */
function flow_notiser_message_is_quote(array $message): bool
{
    $src = (string) ($message['source'] ?? '');
    $kind = (string) ($message['kind'] ?? '');
    $blob = (string) ($message['subject'] ?? '') . "\n" . (string) ($message['body'] ?? '') . "\n" . (string) ($message['body_text'] ?? '');
    if ($kind === 'offert' || str_contains($blob, '[Bilaga:') || flow_notiser_pdf_key($blob) !== '') {
        return true;
    }
    if (!str_starts_with($src, 'outbound')) {
        return false;
    }
    return preg_match('/offert/iu', (string) ($message['subject'] ?? '')) === 1;
}

/** @param array<string, mixed> $thread */
function flow_notiser_quote_company(array $thread): string
{
    $brand = (string) ($thread['brand'] ?? $thread['company'] ?? '');
    if ($brand === 'branch') {
        $brand = 'branch';
    }
    if (in_array($brand, flow_company_scan_ids(), true)) {
        return $brand;
    }
    if (isset($thread['messages']) && is_array($thread['messages']) && function_exists('flow_inkorg_thread_company')) {
        $company = flow_inkorg_thread_company($thread);
        if (in_array($company, flow_company_scan_ids(), true)) {
            return $company;
        }
    }
    return flow_company_fallback();
}

/** @param array<string, mixed> $mark @return list<string> */
function flow_notiser_mark_products(array $mark, string $fallback): array
{
    $products = [];
    foreach ((array) ($mark['products'] ?? []) as $product) {
        $product = trim((string) $product);
        if ($product !== '') {
            $products[$product] = $product;
        }
    }
    $one = trim((string) ($mark['product'] ?? ''));
    if ($one !== '') {
        $products[$one] = $one;
    }
    if ($products === [] && $fallback !== '') {
        $products[$fallback] = $fallback;
    }
    return array_values($products);
}

function flow_notiser_quote_events_on_thread(array $thread, callable $add, bool $solSplit): void
{
    $company = flow_notiser_quote_company($thread);
    $face = flow_notiser_thread_face($thread);
    $offer = $face['offer'];
    $lead = $face['lead'];
    $test = flow_notiser_thread_is_test($thread);
    $mark = (array) ($thread['quote_sent'] ?? []);
    $markAt = flow_notiser_moment((string) ($mark['at'] ?? ''));
    if (!$markAt instanceof DateTimeImmutable) {
        $markAt = flow_notiser_moment((string) ($mark['date'] ?? ''));
    }
    $updatedAt = flow_notiser_moment((string) ($thread['updated_at'] ?? ''));
    $seenOk = [];
    $note = static function (string $body, string $created) use ($add, $thread, $company, $offer, $lead, $solSplit, $test, $markAt, $updatedAt, &$seenOk): void {
        if (preg_match('/(?:^|\n)Kort svar:/u', $body) === 1) {
            $answerAt = flow_notiser_moment($created);
            if (!$answerAt instanceof DateTimeImmutable) {
                $answerAt = $markAt instanceof DateTimeImmutable ? $markAt : $updatedAt;
            }
            $add('svarsregler', $answerAt, true, $test, '');
        }
        $parsed = flow_notiser_quote_note($body);
        if ($parsed === null) {
            return;
        }
        $useOffer = $parsed['offer'] !== '' ? $parsed['offer'] : $offer;
        if ($useOffer === '') {
            return;
        }
        $at = flow_notiser_moment($created);
        if (!$at instanceof DateTimeImmutable) {
            $at = $markAt instanceof DateTimeImmutable ? $markAt : $updatedAt;
        }
        foreach (flow_notiser_quote_event_ids($useOffer, $company, $lead, $solSplit) as $id) {
            $add($id, $at, $parsed['ok'], $test, $parsed['ok'] ? '' : $parsed['why']);
            if ($parsed['ok']) {
                $seenOk[$id] = true;
            }
        }
    };
    foreach ((array) ($thread['drafts'] ?? []) as $draft) {
        if (!is_array($draft) || (string) ($draft['kind'] ?? '') !== 'note') {
            continue;
        }
        $note((string) ($draft['body'] ?? ''), (string) ($draft['created_at'] ?? ''));
    }
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        $body = (string) ($message['body'] ?? '');
        $plain = $body . "\n" . (string) ($message['body_text'] ?? '');
        if (flow_notiser_message_is_note($message)) {
            $note($plain, (string) ($message['received_at'] ?? $message['created_at'] ?? ''));
        }
        if (!flow_notiser_message_is_quote($message)) {
            continue;
        }
        $blob = (string) ($message['subject'] ?? '') . "\n" . $plain;
        $pdfKey = flow_notiser_pdf_key($blob);
        $useOffer = trim((string) (($message['labels']['offer'] ?? '')));
        $useCompany = $company;
        if ($pdfKey !== '') {
            $parts = explode('_', $pdfKey, 2);
            $useOffer = (string) ($parts[0] ?? $useOffer);
            $pdfCompany = (string) ($parts[1] ?? '');
            if (in_array($pdfCompany, flow_company_scan_ids(), true)) {
                $useCompany = $pdfCompany;
            }
        }
        if ($useOffer === '') {
            $useOffer = $offer !== '' ? $offer : (string) (flow_notiser_mark_products($mark, '')[0] ?? '');
        }
        if ($useOffer === '') {
            continue;
        }
        $at = flow_notiser_moment((string) ($message['received_at'] ?? $message['sent_at'] ?? ''));
        if (!$at instanceof DateTimeImmutable) {
            $at = $markAt instanceof DateTimeImmutable ? $markAt : $updatedAt;
        }
        $ids = flow_notiser_quote_event_ids($useOffer, $useCompany, $lead, $solSplit);
        foreach ($ids as $id) {
            $add($id, $at, true, $test, '');
            $seenOk[$id] = true;
        }
    }
    $markReady = trim((string) ($mark['source'] ?? '')) !== '' || trim((string) ($mark['date'] ?? '')) !== '' || trim((string) ($mark['at'] ?? '')) !== '';
    if (!$markReady || !$markAt instanceof DateTimeImmutable) {
        return;
    }
    foreach (flow_notiser_mark_products($mark, $offer) as $product) {
        foreach (flow_notiser_quote_event_ids($product, $company, $lead, $solSplit) as $id) {
            if (!empty($seenOk[$id])) {
                continue;
            }
            $add($id, $markAt, true, $test, '');
            $seenOk[$id] = true;
        }
    }
}

function flow_notiser_inbox_sent_events(callable $add, bool $solSplit): void
{
    if (flow_notiser_view_is_light()) {
        return;
    }
    if (!function_exists('flow_store') || !function_exists('flow_ensure_inbox_sent')) {
        return;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    $pdo = $store->pdo();
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    try {
        flow_ensure_inbox_sent($pdo, $driver);
        $rows = flow_notis_repo($pdo)->inboxSentOfferResend();
    } catch (Throwable) {
        return;
    }
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $outcome = (string) ($row['outcome'] ?? '');
        if ($outcome !== '' && $outcome !== 'sent') {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        if ($tid !== '') {
            $ids[$tid] = $tid;
        }
    }
    $metas = [];
    $inkorg = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($inkorg instanceof FlowPdoInkorgStore && $ids !== []) {
        try {
            $metas = $inkorg->threadsByIds(array_values($ids));
        } catch (Throwable) {
            $metas = [];
        }
    }
    if ($metas === []) {
        $metas = flow_notiser_list_companies($ids);
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $outcome = (string) ($row['outcome'] ?? '');
        if ($outcome !== '' && $outcome !== 'sent') {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        $meta = is_array($metas[$tid] ?? null) ? $metas[$tid] : [];
        $meta['id'] = $tid;
        $mark = (array) ($meta['quote_sent'] ?? []);
        $at = flow_notiser_moment((string) ($row['created_at'] ?? ''));
        if (!$at instanceof DateTimeImmutable) {
            $at = flow_notiser_moment((string) ($mark['at'] ?? ''));
        }
        if (!$at instanceof DateTimeImmutable) {
            $at = flow_notiser_moment((string) ($mark['date'] ?? ''));
        }
        $company = flow_notiser_quote_company($meta);
        $test = str_starts_with($tid, 'autotest-') || !empty($meta['test_lead']);
        $lead = flow_notiser_known_lead($meta, $mark);
        foreach (flow_notiser_mark_products($mark, '') as $product) {
            foreach (flow_notiser_quote_event_ids($product, $company, $lead, $solSplit) as $id) {
                $add($id, $at, true, $test, '');
            }
        }
    }
}

function flow_notiser_logged_events(callable $add): void
{
    foreach (flow_notiser_send_log_rows() as $row) {
        $add(
            (string) ($row['notis_id'] ?? ''),
            flow_notiser_moment((string) ($row['sent_at'] ?? '')),
            (int) ($row['ok'] ?? 0) === 1,
            (int) ($row['is_test'] ?? 0) === 1,
            flow_notiser_safe_why((string) ($row['why'] ?? ''))
        );
    }
}

/**
 * Senaste raderna per notis, via indexet (notis_id, sent_at). Skapar ingen tabell.
 * Saknas tabellen blir listan tom.
 *
 * @return list<array<string, mixed>>
 */
function flow_notiser_send_log_rows(): array
{
    if (!function_exists('flow_store')) {
        return [];
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return [];
    }
    if (!$store instanceof FlowPdoStore) {
        return [];
    }
    $ids = flow_notiser_switch_ids();
    if ($ids === []) {
        return [];
    }
    $cut = flow_notiser_cut()->setTimezone(flow_notiser_zone())->modify('-1 day')->format('Y-m-d H:i:s');
    try {
        return flow_notis_repo($store->pdo())->sendLogRows($ids, $cut);
    } catch (Throwable) {
        return [];
    }
}

/** Sidan läser cachen. Saknas tabellen blir det ingen tid, inte ett schemabyggande. */
function flow_notiser_history_read(callable $add): void
{
    if (!function_exists('flow_store')) {
        return;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    try {
        $rows = flow_notis_repo($store->pdo())->historyRows();
    } catch (Throwable) {
        return;
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $add(
            (string) ($row['notis_id'] ?? ''),
            flow_notiser_moment((string) ($row['sent_at'] ?? '')),
            (int) ($row['ok'] ?? 0) === 1,
            (int) ($row['is_test'] ?? 0) === 1,
            flow_notiser_safe_why((string) ($row['why'] ?? ''))
        );
    }
}

const FLOW_NOTIS_HISTORY_REFRESH_SEC = 900;

/**
 * Tick fyller cachen från anteckning, märke och bilaga. Högst 200 händelser.
 * Sidvisning anropar den inte.
 */
function flow_notiser_history_refresh(): void
{
    if (flow_notiser_view_is_light()) {
        return;
    }
    if (!function_exists('flow_store') || !function_exists('flow_ensure_notis_history')) {
        return;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    // Skanningen läser hela inkorg_messages (19 s i live) och ticken kör den varje minut.
    // Historiken är en cache för Notiser-sidan: ett nytt varv var 15:e minut räcker.
    $refreshPdo = $store->pdo();
    $refreshDriver = $refreshPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $lastRefresh = (int) (flow_settings_value($refreshPdo, $refreshDriver, flow_tenant_settings_key('notis_history_refresh_at')) ?? 0);
    if ($lastRefresh > 0 && (time() - $lastRefresh) < FLOW_NOTIS_HISTORY_REFRESH_SEC && empty($GLOBALS['_FLOW_NOTIS_REFRESH_FORCE'])) {
        $GLOBALS['_FLOW_NOTIS_REFRESH_SKIPPED'] = (int) ($GLOBALS['_FLOW_NOTIS_REFRESH_SKIPPED'] ?? 0) + 1;

        return;
    }
    // Stämpla före skanningen: en skanning som kastar får inte köras om varje minut.
    try {
        flow_settings_put($refreshPdo, $refreshDriver, flow_tenant_settings_key('notis_history_refresh_at'), (string) time());
    } catch (Throwable) {
    }
    $events = [];
    $add = static function (string $id, ?DateTimeImmutable $at, bool $ok, bool $test = false, string $why = '') use (&$events): void {
        if ($id === '' || !$at instanceof DateTimeImmutable) {
            return;
        }
        $stamp = flow_notiser_stamp($at);
        if ($stamp === '') {
            return;
        }
        $key = $id . '|' . $stamp . '|' . ($ok ? '1' : '0') . '|' . ($test ? '1' : '0');
        if (isset($events[$key])) {
            return;
        }
        $events[$key] = [
            'id' => $id,
            'at' => $at,
            'stamp' => $at->setTimezone(flow_notiser_zone())->format('Y-m-d H:i:s'),
            'ok' => $ok ? 1 : 0,
            'test' => $test ? 1 : 0,
            'why' => flow_notiser_safe_why($why),
        ];
    };
    try {
        flow_notiser_booking_backfill();
    } catch (Throwable) {
    }
    try {
        flow_notiser_quote_events($add);
    } catch (Throwable) {
        return;
    }
    $rows = array_values($events);
    usort($rows, static function (array $a, array $b): int {
        return $b['at'] <=> $a['at'];
    });
    $rows = array_slice($rows, 0, 200);
    $prev = $GLOBALS['_FLOW_NOTIS_SEND_DDL'] ?? null;
    $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = 1;
    try {
        $pdo = $store->pdo();
        $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_notis_sends($pdo, $driver);
        flow_ensure_notis_history($pdo, $driver);
        flow_notis_repo($pdo)->replaceHistory($rows);
        flow_settings_put($pdo, $driver, flow_tenant_settings_key('notis_history_refresh_at'), (string) time());
    } catch (Throwable) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_NOTIS_SEND_DDL']);
        } else {
            $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = $prev;
        }
    }
    flow_notiser_catalog_forget();
}

/** @return array{offer:string,ok:bool,why:string}|null */
function flow_notiser_quote_note(string $body): ?array
{
    $ok = preg_match('/Offert \((Elbilsladdare|Batteri|Solceller(?: med batteri)?)\) skickad/u', $body, $m) === 1;
    $fail = preg_match('/utskicket misslyckades|Offert skickades inte automatiskt/u', $body) === 1;
    if (!$ok && !$fail) {
        return null;
    }
    $label = $ok ? (string) ($m[1] ?? '') : '';
    if ($label === '' && preg_match('/(Elbilsladdare|Batteri|Solceller)/u', $body, $hit) === 1) {
        $label = (string) $hit[1];
    }
    $offer = match (true) {
        str_starts_with($label, 'Elbilsladdare') => 'laddbox',
        str_starts_with($label, 'Batteri') => 'batteri',
        str_starts_with($label, 'Solceller') => 'sol',
        default => '',
    };
    $success = $ok && !$fail;
    return ['offer' => $offer, 'ok' => $success, 'why' => $success ? '' : flow_notiser_quote_why($body)];
}

/** Orsaken i «Offert skickades inte automatiskt: …» eller «utskicket misslyckades (…)». */
function flow_notiser_quote_why(string $body): string
{
    if (preg_match('/Offert skickades inte automatiskt:\s*(.+)/u', $body, $m) === 1) {
        $why = trim((string) $m[1]);
        $why = (string) preg_replace('/\.\s*Ärendet lämnas till er\.?\s*$/u', '', $why);
        return rtrim($why, ". \t");
    }
    if (preg_match('/utskicket misslyckades(?:\s*\([^)]*\))?/u', $body, $m) === 1) {
        return trim((string) $m[0]);
    }
    return '';
}

function flow_notiser_quote_event_id(string $offer, string $company, string $lead, bool $solSplit): string
{
    if ($offer === 'sol' && $company === 'hq' && $solSplit) {
        if ($lead === 'kopt') {
            return 'offert-sol-hq-kopt';
        }
        if ($lead === 'eget') {
            return 'offert-sol-hq-eget';
        }
        return '';
    }
    if (!isset(flow_notiser_products()[$offer]) || !isset(flow_notiser_companies()[$company])) {
        return '';
    }
    return 'offert-' . $offer . '-' . $company;
}

function flow_notiser_booking_face(int $id): array
{
    $face = ['job' => '', 'company' => ''];
    if ($id <= 0 || !function_exists('flow_store')) {
        return $face;
    }
    try {
        $row = flow_store()->getBooking($id);
    } catch (Throwable) {
        return $face;
    }
    if (!is_array($row)) {
        return $face;
    }
    $job = strtolower(trim((string) ($row['job_type'] ?? '')));
    if (function_exists('flow_normalize_job_key')) {
        $job = (string) (flow_normalize_job_key($job) ?? $job);
    }
    $company = function_exists('flow_calendar_mail_company') ? flow_calendar_mail_company($row) : (string) ($row['company'] ?? '');
    return ['job' => $job, 'company' => $company];
}

function flow_notiser_booking_events(callable $add): void
{
    $GLOBALS['_FLOW_NOTIS_BOOKING_SCAN'] = (int) ($GLOBALS['_FLOW_NOTIS_BOOKING_SCAN'] ?? 0) + 1;
    /** @var list<array{kind:string,id:int,channel:string,at:?DateTimeImmutable,ok:bool}> $pending */
    $pending = [];
    $queue = static function (string $kind, int $id, string $channel, ?DateTimeImmutable $at, bool $ok) use (&$pending): void {
        $pending[] = ['kind' => $kind, 'id' => $id, 'channel' => $channel, 'at' => $at, 'ok' => $ok];
    };
    if (function_exists('flow_sms_sent_store')) {
        foreach (flow_sms_sent_store() as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $bid = (int) $id;
            if (!empty($row['email'])) {
                $queue('channel', $bid, 'mail', flow_notiser_moment((string) ($row['email_at'] ?? '')), empty($row['email_error']));
            }
            if (!empty($row['sms'])) {
                $queue('channel', $bid, 'sms', flow_notiser_moment((string) ($row['sms_at'] ?? '')), empty($row['sms_error']));
            }
            if (!empty($row['email_error'])) {
                $queue('channel', $bid, 'mail', flow_notiser_moment((string) ($row['email_error_at'] ?? $row['email_at'] ?? '')), false);
            }
            if (!empty($row['sms_error'])) {
                $queue('channel', $bid, 'sms', flow_notiser_moment((string) ($row['sms_error_at'] ?? $row['sms_at'] ?? '')), false);
            }
            if (!empty($row['move_email'])) {
                $queue('move', $bid, 'mail', flow_notiser_moment((string) ($row['move_email_at'] ?? '')), empty($row['move_email_error']));
            }
        }
    }
    if (function_exists('flow_calendar_log_read')) {
        $log = flow_calendar_log_read();
        foreach ((array) ($log['entries'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = (string) ($entry['type'] ?? '');
            if ($type !== 'mail' && $type !== 'sms') {
                continue;
            }
            $queue('channel', (int) ($entry['booking_id'] ?? 0), $type, flow_notiser_moment((string) ($entry['at'] ?? '')), true);
        }
    }
    if ($pending !== [] && function_exists('flow_bookings_warm') && function_exists('flow_store')) {
        $ids = [];
        foreach ($pending as $item) {
            if ($item['id'] > 0) {
                $ids[$item['id']] = $item['id'];
            }
        }
        try {
            $store = flow_store();
            if ($store instanceof FlowStore && $ids !== []) {
                flow_bookings_warm($store, array_values($ids));
            }
        } catch (Throwable) {
        }
    }
    $seen = [];
    foreach ($pending as $item) {
        $at = $item['at'];
        $bid = $item['id'];
        if ($item['kind'] === 'move') {
            if (!$at instanceof DateTimeImmutable || $bid <= 0) {
                continue;
            }
            $moveFace = flow_notiser_booking_face($bid);
            $moveCompany = $moveFace['company'] !== '' ? flow_company_pick($moveFace['company']) : '';
            if ($moveCompany !== '') {
                $add('flytt-' . $moveCompany, $at, $item['ok']);
            }
            continue;
        }
        if (!$at instanceof DateTimeImmutable || $bid <= 0) {
            continue;
        }
        $face = flow_notiser_booking_face($bid);
        if ($face['job'] === '' || $face['company'] === '') {
            continue;
        }
        $key = $item['channel'] . '|' . $bid . '|' . $at->format('Y-m-d H:i');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $prefix = $item['channel'] === 'sms' ? 'sms-' : 'bekraft-';
        $add($prefix . $face['job'] . '-' . $face['company'], $at, $item['ok']);
    }
}

/**
 * Tick läser sms_sent och kalenderloggen en gång och skriver mall-id, tid och ok.
 * Sidan anropar den inte. Flaggan notis_booking_backfill hindrar en ny läsning.
 */
function flow_notiser_booking_backfill(): void
{
    if (flow_notiser_view_is_light()) {
        return;
    }
    if (!function_exists('flow_store') || !function_exists('flow_ensure_notis_sends') || !function_exists('flow_settings_read')) {
        return;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    $pdo = $store->pdo();
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    $read = flow_settings_read($pdo, $driver, flow_tenant_settings_key('notis_booking_backfill'));
    if (empty($read['ok']) || ($read['value'] ?? null) === 'ok') {
        return;
    }
    $events = [];
    $add = static function (string $id, ?DateTimeImmutable $at, bool $ok, bool $test = false, string $why = '') use (&$events): void {
        if ($id === '' || !$at instanceof DateTimeImmutable || !in_array($id, flow_notiser_switch_ids(), true)) {
            return;
        }
        $stamp = $at->setTimezone(flow_notiser_zone())->format('Y-m-d H:i:s');
        $key = $id . '|' . $stamp . '|' . ($ok ? '1' : '0') . '|' . ($test ? '1' : '0');
        if (isset($events[$key])) {
            return;
        }
        $events[$key] = [$id, $stamp, $ok ? 1 : 0, $test ? 1 : 0, flow_notiser_safe_why($why)];
    };
    try {
        flow_notiser_booking_events($add);
    } catch (Throwable) {
        return;
    }
    $prev = $GLOBALS['_FLOW_NOTIS_SEND_DDL'] ?? null;
    $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = 1;
    try {
        flow_ensure_notis_sends($pdo, $driver);
        $repo = flow_notis_repo($pdo);
        $have = $repo->sendKeys();
        foreach ($events as $key => $row) {
            if (!isset($have[$key])) {
                $repo->insertSend((string) $row[0], (string) $row[1], (int) $row[2], (int) $row[3], (string) $row[4]);
            }
        }
        if (function_exists('flow_settings_put')) {
            flow_settings_put($pdo, $driver, flow_tenant_settings_key('notis_booking_backfill'), 'ok');
        }
    } catch (Throwable) {
        return;
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_NOTIS_SEND_DDL']);
        } else {
            $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = $prev;
        }
    }
    flow_notiser_catalog_forget();
}

function flow_notiser_apply(array $rows): array
{
    $events = flow_notiser_events();
    $cut = flow_notiser_cut();
    $zone = flow_notiser_zone();
    foreach ($rows as $i => $row) {
        $list = $events[$row['id']] ?? [];
        $unique = [];
        foreach ($list as $event) {
            if (!is_array($event) || !$event['at'] instanceof DateTimeImmutable) {
                continue;
            }
            $minute = $event['at']->setTimezone($zone)->format('Y-m-d H:i');
            $key = $minute . '|' . (!empty($event['ok']) ? '1' : '0') . '|' . (!empty($event['test']) ? '1' : '0');
            if (!isset($unique[$key])) {
                $unique[$key] = $event;
            }
        }
        $count = 0;
        $lastOk = null;
        $lastTest = null;
        $lastFail = null;
        foreach ($unique as $event) {
            if (!empty($event['test'])) {
                if (!empty($event['ok']) && ($lastTest === null || $event['at'] > $lastTest['at'])) {
                    $lastTest = $event;
                }
                continue;
            }
            if (!empty($event['ok'])) {
                if ($event['at'] >= $cut) {
                    $count++;
                }
                if ($lastOk === null || $event['at'] > $lastOk['at']) {
                    $lastOk = $event;
                }
                continue;
            }
            if ($lastFail === null || $event['at'] > $lastFail['at']) {
                $lastFail = $event;
            }
        }
        $problems = array_values(array_unique(array_filter(array_map('strval', (array) ($row['problems'] ?? [])))));
        if ($lastFail !== null && ($lastOk === null || $lastFail['at'] >= $lastOk['at'])) {
            $why = flow_notiser_safe_why((string) ($lastFail['why'] ?? ''));
            $line = $why !== '' ? 'senaste utskicket misslyckades: ' . $why : 'senaste utskicket misslyckades';
            if (!in_array($line, $problems, true)) {
                $problems[] = $line;
            }
        }
        $rows[$i]['problems'] = $problems;
        $rows[$i]['problem'] = implode(' · ', $problems);
        $rows[$i]['last_used'] = $lastOk !== null ? flow_notiser_stamp($lastOk['at']) : '';
        $rows[$i]['last_test'] = $lastTest !== null ? flow_notiser_stamp($lastTest['at']) : '';
        $rows[$i]['sends_30d'] = $count;
        $enabled = flow_notiser_is_on((string) ($row['id'] ?? ''));
        $rows[$i]['enabled'] = $enabled;
        if (!$enabled) {
            $rows[$i]['status'] = 'Av';
        } elseif ($problems !== []) {
            $rows[$i]['status'] = 'Problem';
        } else {
            $rows[$i]['status'] = 'Aktiv';
        }
        $rows[$i] = flow_notiser_relax_owner_status($rows[$i]);
    }
    return $rows;
}

function flow_notiser_public_row(array $row): array
{
    $attachments = [];
    foreach ((array) ($row['attachments'] ?? []) as $att) {
        if (!is_array($att)) {
            continue;
        }
        $attachments[] = [
            'name' => (string) ($att['name'] ?? ''),
            'bytes' => (int) ($att['bytes'] ?? 0),
            'size' => flow_notiser_bytes_label((int) ($att['bytes'] ?? 0)),
            'missing' => !empty($att['missing']),
            'href' => (string) ($att['href'] ?? ''),
        ];
    }
    return [
        'id' => (string) ($row['id'] ?? ''),
        'name' => (string) ($row['name'] ?? ''),
        'channel' => (string) ($row['channel'] ?? ''),
        'company' => (string) ($row['company_label'] ?? ''),
        'product' => (string) ($row['product_label'] ?? ''),
        'stage' => (string) ($row['stage'] ?? ''),
        'trigger' => (string) ($row['trigger'] ?? ''),
        'sender' => (string) ($row['sender'] ?? ''),
        'last_used' => (string) ($row['last_used'] ?? ''),
        'last_test' => (string) ($row['last_test'] ?? ''),
        'sends_30d' => (int) ($row['sends_30d'] ?? 0),
        'status' => (string) ($row['status'] ?? ''),
        'enabled' => !array_key_exists('enabled', $row) || !empty($row['enabled']),
        'problem' => (string) ($row['problem'] ?? ''),
        'source' => (string) ($row['source'] ?? ''),
        'edit' => (string) ($row['edit'] ?? ''),
        'body' => (string) ($row['body'] ?? ''),
        'updated_by' => (string) ($row['updated_by'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'can_restore' => !empty($row['can_restore']),
        'pdf_key' => (string) ($row['pdf_key'] ?? ''),
        'pdf_updated_by' => (string) ($row['pdf_updated_by'] ?? ''),
        'pdf_updated_at' => (string) ($row['pdf_updated_at'] ?? ''),
        'pdf_can_restore' => !empty($row['pdf_can_restore']),
        'editable' => !array_key_exists('editable', $row) || !empty($row['editable']),
        'attachments' => $attachments,
    ];
}

/** Bolag från inkorg_list för de id:n som behövs. Hela inkorgen byggs inte. */
function flow_notiser_list_companies(array $ids): array
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return [];
    }
    $want = [];
    foreach ($ids as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $want[$id] = $id;
        }
    }
    $want = array_slice(array_values($want), 0, 200);
    if ($want === []) {
        return [];
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        $rows = flow_inbox_threads($store->pdo())->listCompanyForIds($want);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $company = (string) ($row['company'] ?? '');
        $out[$tid] = ['id' => $tid, 'company' => $company, 'brand' => $company];
    }

    return $out;
}

function flow_notiser_catalog_forget(): void
{
    unset($GLOBALS['_FLOW_NOTIS_CATALOG'], $GLOBALS['_FLOW_NOTIS_CATALOG_UNTIL']);
    if (function_exists('apcu_delete')) {
        apcu_delete(flow_notiser_catalog_apcu_key());
    }
    $file = flow_notiser_catalog_cache_file();
    if (is_file($file)) {
        @unlink($file);
    }
}

/** Fas 4: katalogen läser kundens brytare och mallar, så cachen är per kund. Tenant 1 behåller dagens nyckel. */
function flow_notiser_catalog_apcu_key(): string
{
    return flow_tenant_settings_key('flow_notis_cat_v1');
}

function flow_notiser_catalog_cache_file(): string
{
    $salt = (function_exists('flow_data_dir') ? flow_data_dir() : 'flow') . (flow_tenant_param() === 1 ? '' : '.t' . flow_tenant_param());

    return rtrim(sys_get_temp_dir(), '/') . '/flow-notis-cat-' . substr(hash('sha256', $salt), 0, 16);
}

/** @return list<array<string, mixed>>|null */
function flow_notiser_catalog_cached(): ?array
{
    $now = time();
    $mem = $GLOBALS['_FLOW_NOTIS_CATALOG'] ?? null;
    if (is_array($mem) && (int) ($GLOBALS['_FLOW_NOTIS_CATALOG_UNTIL'] ?? 0) >= $now) {
        return $mem;
    }
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch(flow_notiser_catalog_apcu_key(), $ok);
        if ($ok && is_array($hit) && is_array($hit['rows'] ?? null) && (int) ($hit['until'] ?? 0) >= $now) {
            $GLOBALS['_FLOW_NOTIS_CATALOG'] = $hit['rows'];
            $GLOBALS['_FLOW_NOTIS_CATALOG_UNTIL'] = (int) $hit['until'];

            return $hit['rows'];
        }
    }
    $file = flow_notiser_catalog_cache_file();
    if (!is_file($file)) {
        return null;
    }
    $raw = file_get_contents($file);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded) || !is_array($decoded['rows'] ?? null) || (int) ($decoded['until'] ?? 0) < $now) {
        return null;
    }
    $GLOBALS['_FLOW_NOTIS_CATALOG'] = $decoded['rows'];
    $GLOBALS['_FLOW_NOTIS_CATALOG_UNTIL'] = (int) $decoded['until'];

    return $decoded['rows'];
}

/** @param list<array<string, mixed>> $rows */
function flow_notiser_catalog_store(array $rows): void
{
    $until = time() + 45;
    $GLOBALS['_FLOW_NOTIS_CATALOG'] = $rows;
    $GLOBALS['_FLOW_NOTIS_CATALOG_UNTIL'] = $until;
    $bag = ['until' => $until, 'rows' => $rows];
    if (function_exists('apcu_store')) {
        apcu_store(flow_notiser_catalog_apcu_key(), $bag, 45);
    }
    $json = json_encode($bag, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return;
    }
    $file = flow_notiser_catalog_cache_file();
    if (file_put_contents($file, $json, LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
}

function flow_notiser_catalog(): array
{
    if (flow_notiser_view_is_light()) {
        $cached = flow_notiser_catalog_cached();
        if ($cached !== null) {
            return $cached;
        }
    }
    $GLOBALS['_FLOW_NOTIS_CATALOG_BUILDS'] = (int) ($GLOBALS['_FLOW_NOTIS_CATALOG_BUILDS'] ?? 0) + 1;
    $rows = [];
    foreach (flow_notiser_rows() as $row) {
        $rows[] = flow_notiser_decorate($row);
    }
    $out = flow_notiser_apply($rows);
    if (flow_notiser_view_is_light()) {
        flow_notiser_catalog_store($out);
    }

    return $out;
}

function flow_notiser_list(): array
{
    $items = [];
    foreach (flow_notiser_catalog() as $row) {
        $items[] = flow_notiser_public_row($row);
    }
    return ['ok' => true, 'items' => $items];
}

function flow_notiser_counts(array $rows): array
{
    $counts = ['all' => count($rows), 'Aktiv' => 0, 'Av' => 0, 'Problem' => 0];
    foreach ($rows as $row) {
        $status = (string) ($row['status'] ?? '');
        if (isset($counts[$status])) {
            $counts[$status]++;
        }
    }
    return $counts;
}

/** Sökfrasen: trimmad, utan styrtecken, högst 80 tecken. Gamla co/pr läses inte. */
function flow_notiser_clean_q(string $q): string
{
    $q = (string) preg_replace('/\p{C}+/u', ' ', $q);
    $q = trim($q);
    return mb_strlen($q, 'UTF-8') > 80 ? mb_substr($q, 0, 80, 'UTF-8') : $q;
}

/** Taggar för en mall, ur raden: produkt, bolag och stadium. Tomma och dubbletter bort. @return list<string> */
function flow_notiser_row_tags(array $row): array
{
    $products = flow_notiser_product_filters();
    $product = (string) ($row['product'] ?? '');
    $tags = [];
    foreach ([$products[$product] ?? $product, (string) ($row['company_label'] ?? ''), (string) ($row['stage'] ?? '')] as $tag) {
        $tag = trim((string) $tag);
        if ($tag !== '' && !in_array($tag, $tags, true)) {
            $tags[] = $tag;
        }
    }
    return $tags;
}

/** Sökbar text för en mall: namn och taggar i gemener. Samma som data-q på kortet. */
function flow_notiser_haystack(array $row): string
{
    return mb_strtolower(trim((string) ($row['name'] ?? '') . ' ' . implode(' ', flow_notiser_row_tags($row))), 'UTF-8');
}

/** Alla ord i q måste finnas som delsträng i namnet eller taggarna. Tom q matchar allt. */
function flow_notiser_search_match(array $row, string $q): bool
{
    $terms = preg_split('/\s+/u', mb_strtolower(trim($q), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($terms === []) {
        return true;
    }
    $haystack = flow_notiser_haystack($row);
    foreach ($terms as $term) {
        if (!str_contains($haystack, $term)) {
            return false;
        }
    }
    return true;
}

function flow_notiser_filter_from_request(): array
{
    $ch = (string) ($_GET['ch'] ?? '');
    $st = (string) ($_GET['st'] ?? '');
    return [
        'ch' => in_array($ch, ['mail', 'sms'], true) ? $ch : '',
        'st' => in_array($st, ['Aktiv', 'Av', 'Problem'], true) ? $st : '',
        'q' => flow_notiser_clean_q((string) ($_GET['q'] ?? '')),
    ];
}

function flow_notiser_filter(array $rows, array $filter): array
{
    $out = [];
    foreach ($rows as $row) {
        if (($filter['ch'] ?? '') !== '' && (string) ($row['channel'] ?? '') !== $filter['ch']) {
            continue;
        }
        if (($filter['st'] ?? '') !== '' && (string) ($row['status'] ?? '') !== $filter['st']) {
            continue;
        }
        if (!flow_notiser_search_match($row, (string) ($filter['q'] ?? ''))) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

function flow_notiser_url(array $filter): string
{
    $flik = (string) ($filter['flik'] ?? '');
    if (!in_array($flik, ['alla', 'notiser', 'offerter'], true)) {
        $flik = 'notiser';
    }
    $query = ['p' => 'utskick', 'flik' => $flik];
    foreach (['ch', 'st'] as $key) {
        $value = trim((string) ($filter[$key] ?? ''));
        if ($value !== '') {
            $query[$key] = $value;
        }
    }
    $search = flow_notiser_clean_q((string) ($filter['q'] ?? ''));
    if ($search !== '') {
        $query['q'] = $search;
    }
    return flow_url('index.php?' . http_build_query($query));
}

/**
 * Tillbaka till Påminnelser efter notiser.*-POST. Med ch, st och q från formuläret.
 * Gamla co och pr ignoreras. Sökfrasen går genom samma rensning som sidan.
 *
 * @param array<string, mixed> $post
 */
function flow_notiser_post_redirect(array $post, string $flash): string
{
    $flik = trim((string) ($post['flik'] ?? ''));
    if (!in_array($flik, ['alla', 'notiser', 'offerter'], true)) {
        $flik = 'notiser';
    }
    $ch = trim((string) ($post['ch'] ?? ''));
    $st = trim((string) ($post['st'] ?? ''));
    $query = ['p' => 'utskick', 'flik' => $flik, 'flash' => $flash];
    if (in_array($ch, ['mail', 'sms'], true)) {
        $query['ch'] = $ch;
    }
    if (in_array($st, ['Aktiv', 'Av', 'Problem'], true)) {
        $query['st'] = $st;
    }
    $search = flow_notiser_clean_q((string) ($post['q'] ?? ''));
    if ($search !== '') {
        $query['q'] = $search;
    }
    return flow_url('index.php?' . http_build_query($query));
}

function flow_notiser_store_path(): string
{
    return flow_data_dir() . '/notiser/mallar.json';
}

function flow_notiser_pdf_max_bytes(): int
{
    return 8 * 1024 * 1024;
}

/** @return array{items: array<string, array<string, mixed>>, pdf: array<string, array<string, mixed>>} */
function flow_notiser_store_read(): array
{
    if (isset($GLOBALS['_FLOW_NOTIS_STORE']) && is_array($GLOBALS['_FLOW_NOTIS_STORE'])) {
        return $GLOBALS['_FLOW_NOTIS_STORE'];
    }
    if (function_exists('flow_cutover_notiser_store')) {
        $sql = flow_cutover_notiser_store();
        if (is_array($sql)) {
            $GLOBALS['_FLOW_NOTIS_STORE'] = $sql;

            return $sql;
        }
    }
    $path = flow_notiser_store_path();
    if (!is_file($path) || flow_tenant_param() !== 1) { // fas 4: JSON-filen är flows; andra kunder läser bara SQL
        $GLOBALS['_FLOW_NOTIS_STORE'] = ['items' => [], 'pdf' => []];

        return $GLOBALS['_FLOW_NOTIS_STORE'];
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        $GLOBALS['_FLOW_NOTIS_STORE'] = ['items' => [], 'pdf' => []];

        return $GLOBALS['_FLOW_NOTIS_STORE'];
    }
    $store = [
        'items' => is_array($data['items'] ?? null) ? $data['items'] : [],
        'pdf' => is_array($data['pdf'] ?? null) ? $data['pdf'] : [],
    ];
    $GLOBALS['_FLOW_NOTIS_STORE'] = $store;

    return $store;
}

/** @param array{items: array<string, array<string, mixed>>, pdf: array<string, array<string, mixed>>} $store */
function flow_notiser_store_write(array $store): void
{
    unset($GLOBALS['_FLOW_NOTIS_STORE']);
    if (function_exists('flow_notiser_catalog_forget')) {
        flow_notiser_catalog_forget();
    }
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', static function (array $current) use ($store): array {
            unset($current);

            return $store;
        });

        return;
    }
    if (flow_tenant_param() !== 1) {
        throw new RuntimeException('Kunde inte spara mallen.'); // fas 4: JSON-filen är flows; andra kunder sparar bara i SQL
    }
    $dir = dirname(flow_notiser_store_path());
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte spara mallen.');
    }
    $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents(flow_notiser_store_path(), $json, LOCK_EX) === false) {
        throw new RuntimeException('Kunde inte spara mallen.');
    }
}

/**
 * En notisrad (slot «item» eller «pdf»). Är hela lagret redan läst i den här körningen används det, annars läses bara raden
 * (SQL), så att offertbygget inte laddar alla PDF:er. Utan SQL: hela lagret som förut.
 *
 * @return array<string, mixed>|null
 */
function flow_notiser_store_slot(string $slot, string $id): ?array
{
    if (!isset($GLOBALS['_FLOW_NOTIS_STORE']) && function_exists('flow_cutover_notiser_row')) {
        $row = flow_cutover_notiser_row($slot, $id);
        if (is_array($row)) {
            return $row === [] ? null : $row;
        }
    }
    $item = flow_notiser_store_read()[$slot === 'pdf' ? 'pdf' : 'items'][$id] ?? null;

    return is_array($item) ? $item : null;
}

function flow_notiser_lagrad_body(string $id): string
{
    $item = flow_notiser_store_slot('item', $id);
    if (!is_array($item)) {
        return '';
    }

    return trim((string) ($item['body'] ?? ''));
}

function flow_notiser_active_body(string $id): string
{
    if (function_exists('flow_offert_mall_id_fran_notis') && function_exists('flow_offert_mall_text_aktiv')) {
        $mall = flow_offert_mall_id_fran_notis($id);
        if ($mall !== '') {
            if (function_exists('flow_offert_mall_aterstalld') && flow_offert_mall_aterstalld($mall)) {
                return '';
            }
            $aktiv = flow_offert_mall_text_aktiv($mall);
            if (is_array($aktiv)) {
                $body = trim((string) ($aktiv['body'] ?? ''));
                if ($body !== '') {
                    return $body;
                }
            }
        }
    }
    return flow_notiser_lagrad_body($id);
}

function flow_notiser_text(string $id, string $fallback): string
{
    $body = flow_notiser_active_body($id);
    return $body !== '' ? $body : $fallback;
}

function flow_notiser_editable_ids(): array
{
    $ids = ['svarsregler', 'flytt-hq', 'flytt-branch'];
    foreach (array_keys(flow_notiser_companies()) as $company) {
        foreach (array_keys(flow_notiser_products()) as $job) {
            $ids[] = 'bekraft-' . $job . '-' . $company;
            if (!($job === 'sol' && $company === 'branch')) {
                $ids[] = 'sms-' . $job . '-' . $company;
            }
            if ($job === 'service') {
                continue;
            }
            if ($job === 'sol' && in_array($company, ['hq', 'branch'], true)) {
                $ids[] = 'offert-sol-' . $company . '-kopt';
                $ids[] = 'offert-sol-' . $company . '-eget';
                $ids[] = 'offert-sol-' . $company;
                continue;
            }
            $ids[] = 'offert-' . $job . '-' . $company;
        }
    }
    return $ids;
}

function flow_notiser_pdf_key_for(string $id): string
{
    if (preg_match('/^offert-sol-(hq|branch)(?:-(?:kopt|eget))?$/', $id, $sol) === 1) {
        return 'sol_' . $sol[1];
    }
    if (preg_match('/^offert-(laddbox|batteri|sol)-(hq|branch)$/', $id, $m) !== 1) {
        return '';
    }
    $key = $m[1] . '_' . $m[2];
    return function_exists('flow_auto_asset_keys') && in_array($key, flow_auto_asset_keys(), true) ? $key : '';
}

function flow_notiser_pdf_prev_path(string $key): string
{
    return flow_auto_pdf_path($key) . '.prev';
}

function flow_notiser_pdf_can_restore(string $key, array $pdf): bool
{
    if (trim((string) ($pdf['previous_b64'] ?? '')) !== '') {
        return true;
    }

    return !empty($pdf['has_previous']) && is_file(flow_notiser_pdf_prev_path($key));
}

function flow_notiser_quote_pdf_bytes(string $key): ?string
{
    if (!function_exists('flow_cutover_sql') || !flow_cutover_sql('notiser')) {
        return null;
    }
    $pdf = flow_notiser_store_slot('pdf', $key);
    if (!is_array($pdf)) {
        return null;
    }
    $b64 = (string) ($pdf['bytes_b64'] ?? '');
    if ($b64 === '') {
        return null;
    }
    $raw = base64_decode($b64, true);

    return is_string($raw) && $raw !== '' ? $raw : null;
}

/** Filnamn som får ligga i ett mejl. Inget katalogtecken. */
function flow_notiser_safe_pdf_name(string $name): string
{
    $name = flow_filnamn_utf8($name);
    $name = str_replace(["\0", '\\', '/'], '', trim($name));
    $name = basename($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    if (!str_ends_with(strtolower($name), '.pdf')) {
        $name .= '.pdf';
    }
    if (strlen($name) > 180) {
        $name = substr($name, 0, 176) . '.pdf';
    }

    return $name;
}

/**
 * Dokumenttiteln i PDF:ens Info-objekt. Outline-rubriker (Slide 1) ignoreras.
 */
function flow_notiser_pdf_title(string $bytes): string
{
    if (!preg_match('/\/Info\s+(\d+)\s+0\s+R/', $bytes, $info)) {
        return '';
    }
    $num = $info[1];
    if (!preg_match('/(?:\A|\n)' . preg_quote($num, '/') . ' 0 obj\s*<<(.*?)>>/s', $bytes, $obj)) {
        return '';
    }
    $dict = (string) $obj[1];
    $text = '';
    if (preg_match('/\/Title\s*<([0-9A-Fa-f]+)>/', $dict, $hex)) {
        $raw = $hex[1];
        if (str_starts_with(strtoupper($raw), 'FEFF')) {
            $raw = substr($raw, 4);
        }
        if (strlen($raw) < 4 || strlen($raw) % 4 !== 0) {
            return '';
        }
        $bin = hex2bin($raw);
        if (!is_string($bin) || $bin === '') {
            return '';
        }
        $text = mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
    } elseif (preg_match('/\/Title\s*\((.*?)\)/s', $dict, $lit)) {
        $text = stripcslashes($lit[1]);
    }
    $text = trim(str_replace(["\0", "\r", "\n"], '', $text));

    return $text;
}

/**
 * Namn på bilagan. Sparat uppladdningsnamn vinner. Annars dokumenttiteln.
 * En test-PDF utan titel behåller det historiska namnet. En riktig PDF med
 * titel som inte går att läsa ger tomt, så det gamla namnet inte används.
 */
function flow_notiser_pdf_filename(string $key, string $bytes): string
{
    $meta = flow_notiser_store_slot('pdf', $key);
    if (is_array($meta)) {
        $stored = flow_notiser_safe_pdf_name((string) ($meta['name'] ?? ''));
        if ($stored !== '') {
            return $stored;
        }
    }
    $title = flow_notiser_pdf_title($bytes);
    if ($title !== '') {
        return flow_notiser_safe_pdf_name($title);
    }
    if (!str_contains($bytes, '/Title')) {
        return function_exists('flow_auto_pdf_name') ? flow_auto_pdf_name($key) : flow_notiser_disk_name($key);
    }

    return '';
}

/**
 * PDF som Notiser sparat. SQL-bytes om de finns, annars filen save_pdf skriver.
 * Den incheckade NEO-PDF:en används inte.
 *
 * @return array{bytes:string,name:string}
 */
function flow_notiser_quote_pdf_load(string $key): array
{
    $empty = ['bytes' => '', 'name' => ''];
    $bytes = flow_notiser_quote_pdf_bytes($key);
    if (!is_string($bytes) || $bytes === '') {
        $path = function_exists('flow_auto_pdf_path') ? flow_auto_pdf_path($key) : flow_notiser_disk_path($key);
        if ($path === '' || !is_file($path)) {
            return $empty;
        }
        $file = file_get_contents($path);
        $bytes = is_string($file) ? $file : '';
    }
    if ($bytes === '' || !str_starts_with($bytes, '%PDF')) {
        return $empty;
    }
    $name = flow_notiser_pdf_filename($key, $bytes);
    if ($name === '') {
        return ['bytes' => $bytes, 'name' => ''];
    }

    return ['bytes' => $bytes, 'name' => $name];
}

/**
 * Text och PDF för sol och batteri, båda leadtyperna.
 * Sparad notis, eller standardtexten när mallen just återställts.
 * En tom notis utan återställning håller utskicket. Ingen NEO-PDF.
 *
 * @return array{ok:bool,id:string,variant:string,body:string,pdf_key:string,pdf_name:string,pdf_bytes:string,error:string}
 */
function flow_notiser_quote_material(string $offer, string $company, string $variant = ''): array
{
    $offer = $offer === 'sol+batteri' ? 'sol' : $offer;
    $blank = [
        'ok' => false,
        'id' => '',
        'variant' => '',
        'body' => '',
        'pdf_key' => '',
        'pdf_name' => '',
        'pdf_bytes' => '',
        'error' => 'notisen saknas',
    ];
    if (!in_array($offer, ['sol', 'batteri'], true) || !in_array($company, ['hq', 'branch'], true)) {
        $blank['error'] = 'notisen saknas för ' . $offer;

        return $blank;
    }
    $split = $offer === 'sol' && in_array($company, ['hq', 'branch'], true);
    if ($split && $variant !== 'kopt' && $variant !== 'eget') {
        $blank['error'] = 'notis-text saknas för offert-sol-' . $company;

        return $blank;
    }
    $id = flow_notiser_quote_notice_id($offer, $company, $variant, $split);
    $pdfKey = flow_notiser_pdf_key_for($id);
    $blank['id'] = $id;
    $blank['variant'] = $split ? $variant : '';
    $blank['pdf_key'] = $pdfKey;
    $body = flow_notiser_active_body($id);
    if ($body === '' && function_exists('flow_offert_mall_id_fran_notis') && function_exists('flow_offert_mall_aterstalld') && function_exists('flow_offert_mall_innehall')) {
        $mall = flow_offert_mall_id_fran_notis($id);
        if ($mall !== '' && flow_offert_mall_aterstalld($mall)) {
            $body = trim((string) (flow_offert_mall_innehall($mall)['body'] ?? ''));
        }
    }
    if ($body === '') {
        $blank['error'] = 'notis-text saknas för ' . $id;

        return $blank;
    }
    if ($pdfKey === '') {
        $blank['error'] = 'notis-pdf saknas för ' . $id;

        return $blank;
    }
    $pdf = flow_notiser_quote_pdf_load($pdfKey);
    if ($pdf['bytes'] === '') {
        $blank['error'] = 'notis-PDF saknas för ' . $pdfKey;
        $blank['body'] = $body;

        return $blank;
    }
    if ($pdf['name'] === '') {
        $blank['error'] = 'notis-PDF-namn saknas för ' . $pdfKey;
        $blank['body'] = $body;
        $blank['pdf_bytes'] = $pdf['bytes'];

        return $blank;
    }

    return [
        'ok' => true,
        'id' => $id,
        'variant' => $split ? $variant : '',
        'body' => $body,
        'pdf_key' => $pdfKey,
        'pdf_name' => $pdf['name'],
        'pdf_bytes' => $pdf['bytes'],
        'error' => '',
    ];
}

function flow_notiser_actor(): string
{
    $email = function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';
    return $email !== '' && str_contains($email, '@') ? $email : 'inloggad';
}

function flow_notiser_glom_body(string $id): void
{
    if (!in_array($id, flow_notiser_editable_ids(), true)) {
        return;
    }
    $apply = static function (array $store) use ($id): array {
        unset($store['items'][$id]);

        return $store;
    };
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', $apply);

        return;
    }
    flow_notiser_store_write($apply(flow_notiser_store_read()));
}

function flow_notiser_save_body(string $id, string $body, string $who): void
{
    if (!in_array($id, flow_notiser_editable_ids(), true)) {
        throw new InvalidArgumentException('Den mallen kan inte redigeras.');
    }
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        throw new InvalidArgumentException('Texten är tom.');
    }
    if (strlen($body) > 50000) {
        throw new InvalidArgumentException('Texten är för lång.');
    }
    $apply = static function (array $store) use ($id, $body, $who): array {
        $current = is_array($store['items'][$id] ?? null) ? $store['items'][$id] : [];
        $previous = array_key_exists('body', $current) ? (string) $current['body'] : '';
        $store['items'][$id] = [
            'body' => $body,
            'previous' => $previous,
            'updated_by' => $who,
            'updated_at' => date('c'),
        ];

        return $store;
    };
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', $apply);

        return;
    }
    flow_notiser_store_write($apply(flow_notiser_store_read()));
}

function flow_notiser_restore_body(string $id, string $who): void
{
    if (!in_array($id, flow_notiser_editable_ids(), true)) {
        throw new InvalidArgumentException('Den mallen kan inte redigeras.');
    }
    $previous = '';
    $apply = static function (array $store) use ($id, $who, &$previous): array {
        $current = is_array($store['items'][$id] ?? null) ? $store['items'][$id] : null;
        if ($current === null || !array_key_exists('previous', $current)) {
            throw new InvalidArgumentException('Det finns ingen tidigare version.');
        }
        $previous = (string) $current['previous'];
        $store['items'][$id] = [
            'body' => $previous,
            'previous' => (string) ($current['body'] ?? ''),
            'updated_by' => $who,
            'updated_at' => date('c'),
        ];

        return $store;
    };
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', $apply);
    } else {
        flow_notiser_store_write($apply(flow_notiser_store_read()));
    }
    flow_notiser_restore_offert_body($id, $previous, $who);
}

/**
 * Offertmallens text är den som skickas (flow_notiser_active_body läser den först). Återställ text ska därför
 * också skriva om den. Tom tidigare text betyder standard, eftersom en tom text inte kan sparas.
 */
function flow_notiser_restore_offert_body(string $id, string $previous, string $who): void
{
    $mallId = function_exists('flow_offert_mall_id_fran_notis') ? flow_offert_mall_id_fran_notis($id) : '';
    if ($mallId === '') {
        return;
    }
    if (trim($previous) === '') {
        if (function_exists('flow_offert_mall_aterstall')) {
            flow_offert_mall_aterstall($mallId, $who); // «redan standard» är ingen fel här
        }

        return;
    }
    $aktiv = function_exists('flow_offert_mall_text_aktiv') ? flow_offert_mall_text_aktiv($mallId) : null;
    $subject = is_array($aktiv) ? trim((string) ($aktiv['subject'] ?? '')) : '';
    if ($subject === '') {
        $post = function_exists('flow_offert_mall_post') ? flow_offert_mall_post($mallId) : null;
        $subject = is_array($post) ? trim((string) ($post['subject'] ?? '')) : '';
    }
    $saved = function_exists('flow_offert_mall_spara_text')
        ? flow_offert_mall_spara_text($mallId, $subject, $previous, $who, true)
        : ['ok' => false, 'error' => 'Kunde inte spara mallen.'];
    if (empty($saved['ok'])) {
        throw new InvalidArgumentException((string) ($saved['error'] ?? 'Kunde inte spara mallen.'));
    }
}

/** Kontroll av PDF-bytes och mall före något sparas. Kastar InvalidArgumentException. */
function flow_notiser_pdf_check(string $id, string $bytes): void
{
    if (flow_notiser_pdf_key_for($id) === '' || !function_exists('flow_auto_pdf_path')) {
        throw new InvalidArgumentException('Den mallen har ingen PDF.');
    }
    if ($bytes === '' || !str_starts_with($bytes, '%PDF')) {
        throw new InvalidArgumentException('Filen är inte en PDF.');
    }
    if (strlen($bytes) > flow_notiser_pdf_max_bytes()) {
        throw new InvalidArgumentException('PDF:en är större än 8 MB.');
    }
}

function flow_notiser_save_pdf(string $id, string $bytes, string $who, string $filename = ''): void
{
    flow_notiser_pdf_check($id, $bytes);
    $key = flow_notiser_pdf_key_for($id);
    $filename = flow_notiser_safe_pdf_name($filename);
    $path = flow_auto_pdf_path($key);
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', static function (array $store) use ($key, $bytes, $who, $path, $filename): array {
            $prevMeta = is_array($store['pdf'][$key] ?? null) ? $store['pdf'][$key] : [];
            $previousBytes = '';
            if (is_string($prevMeta['bytes_b64'] ?? null) && $prevMeta['bytes_b64'] !== '') {
                $decoded = base64_decode((string) $prevMeta['bytes_b64'], true);
                $previousBytes = is_string($decoded) ? $decoded : '';
            }
            if ($previousBytes === '' && is_file($path)) {
                $previousBytes = (string) file_get_contents($path);
            }
            $previousB64 = $previousBytes !== '' ? base64_encode($previousBytes) : '';
            $next = [
                'updated_by' => $who,
                'updated_at' => date('c'),
                'has_previous' => $previousB64 !== '',
                'previous_b64' => $previousB64,
                'bytes_b64' => base64_encode($bytes),
            ];
            if ($filename !== '') {
                $next['name'] = $filename;
            } elseif (is_string($prevMeta['name'] ?? null) && $prevMeta['name'] !== '') {
                $next['name'] = (string) $prevMeta['name'];
            }
            $store['pdf'][$key] = $next;

            return $store;
        });

        return;
    }
    $store = flow_notiser_store_read();
    $prevMeta = is_array($store['pdf'][$key] ?? null) ? $store['pdf'][$key] : [];
    $previousBytes = '';
    if (is_string($prevMeta['bytes_b64'] ?? null) && $prevMeta['bytes_b64'] !== '') {
        $decoded = base64_decode((string) $prevMeta['bytes_b64'], true);
        $previousBytes = is_string($decoded) ? $decoded : '';
    }
    if ($previousBytes === '' && is_file($path)) {
        $previousBytes = (string) file_get_contents($path);
    }
    $previousB64 = $previousBytes !== '' ? base64_encode($previousBytes) : '';
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte spara PDF:en.');
    }
    if (file_put_contents($path, $bytes, LOCK_EX) === false) {
        throw new RuntimeException('Kunde inte spara PDF:en.');
    }
    $next = [
        'updated_by' => $who,
        'updated_at' => date('c'),
        'has_previous' => $previousB64 !== '' || is_file(flow_notiser_pdf_prev_path($key)),
        'previous_b64' => $previousB64,
    ];
    if ($filename !== '') {
        $next['name'] = $filename;
    } elseif (is_string($prevMeta['name'] ?? null) && $prevMeta['name'] !== '') {
        $next['name'] = (string) $prevMeta['name'];
    }
    $store['pdf'][$key] = $next;
    flow_notiser_store_write($store);
}

function flow_notiser_restore_pdf(string $id, string $who): void
{
    $key = flow_notiser_pdf_key_for($id);
    if ($key === '') {
        throw new InvalidArgumentException('Det finns ingen tidigare PDF.');
    }
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('notiser') && function_exists('flow_cutover_locked')) {
        flow_cutover_locked('notiser', static function (array $store) use ($key, $who): array {
            $meta = is_array($store['pdf'][$key] ?? null) ? $store['pdf'][$key] : [];
            $prevB64 = (string) ($meta['previous_b64'] ?? '');
            $old = $prevB64 !== '' ? (string) base64_decode($prevB64, true) : '';
            if (!str_starts_with($old, '%PDF')) {
                $prev = flow_notiser_pdf_prev_path($key);
                $old = $prev !== '' && is_file($prev) ? (string) file_get_contents($prev) : '';
            }
            if (!str_starts_with($old, '%PDF')) {
                throw new InvalidArgumentException('Det finns ingen tidigare PDF.');
            }
            $curB64 = (string) ($meta['bytes_b64'] ?? '');
            $current = $curB64 !== '' ? (string) base64_decode($curB64, true) : '';
            $store['pdf'][$key] = [
                'updated_by' => $who,
                'updated_at' => date('c'),
                'has_previous' => $current !== '',
                'previous_b64' => $current !== '' ? base64_encode($current) : '',
                'bytes_b64' => base64_encode($old),
            ];

            return $store;
        });

        return;
    }
    $store = flow_notiser_store_read();
    $meta = is_array($store['pdf'][$key] ?? null) ? $store['pdf'][$key] : [];
    $prevB64 = (string) ($meta['previous_b64'] ?? '');
    $old = $prevB64 !== '' ? (string) base64_decode($prevB64, true) : '';
    if (!str_starts_with($old, '%PDF')) {
        $prev = flow_notiser_pdf_prev_path($key);
        $old = $prev !== '' && is_file($prev) ? (string) file_get_contents($prev) : '';
    }
    if (!str_starts_with($old, '%PDF')) {
        throw new InvalidArgumentException('Det finns ingen tidigare PDF.');
    }
    $path = flow_auto_pdf_path($key);
    $current = '';
    $sql = function_exists('flow_cutover_sql') && flow_cutover_sql('notiser');
    if ($sql) {
        $curB64 = (string) ($meta['bytes_b64'] ?? '');
        $current = $curB64 !== '' ? (string) base64_decode($curB64, true) : '';
    } else {
        $current = is_file($path) ? (string) file_get_contents($path) : '';
        if (file_put_contents($path, $old, LOCK_EX) === false) {
            throw new RuntimeException('Kunde inte återställa PDF:en.');
        }
    }
    $store['pdf'][$key] = [
        'updated_by' => $who,
        'updated_at' => date('c'),
        'has_previous' => $current !== '',
        'previous_b64' => $current !== '' ? base64_encode($current) : '',
    ];
    if ($sql) {
        $store['pdf'][$key]['bytes_b64'] = base64_encode($old);
    }
    flow_notiser_store_write($store);
}

/** @param array<string, mixed> $file */
function flow_notiser_save_upload(string $id, string $body, array $file, string $who): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $hasPdf = !($error === UPLOAD_ERR_NO_FILE || (string) ($file['tmp_name'] ?? '') === '');
    $bytes = '';
    if ($hasPdf) {
        // Kontrollen görs före texten sparas, så att en felaktig PDF inte lämnar ny text kvar.
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('PDF:en kunde inte läsas.');
        }
        if ((int) ($file['size'] ?? 0) > flow_notiser_pdf_max_bytes()) {
            throw new InvalidArgumentException('PDF:en är större än 8 MB.');
        }
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        flow_notiser_pdf_check($id, $bytes);
    }
    $note = 'Sparad.';
    $mallId = function_exists('flow_offert_mall_id_fran_notis') ? flow_offert_mall_id_fran_notis($id) : '';
    if (trim($body) !== '' && $mallId !== '') {
        $aktiv = function_exists('flow_offert_mall_text_aktiv') ? flow_offert_mall_text_aktiv($mallId) : null;
        $subject = is_array($aktiv) ? trim((string) ($aktiv['subject'] ?? '')) : '';
        if ($subject === '') {
            $post = function_exists('flow_offert_mall_post') ? flow_offert_mall_post($mallId) : null;
            $subject = is_array($post) ? trim((string) ($post['subject'] ?? '')) : '';
        }
        $saved = function_exists('flow_offert_mall_spara_text')
            ? flow_offert_mall_spara_text($mallId, $subject, $body, $who, true)
            : ['ok' => false, 'error' => 'Kunde inte spara mallen.'];
        if (empty($saved['ok'])) {
            throw new InvalidArgumentException((string) ($saved['error'] ?? 'Kunde inte spara mallen.'));
        }
        $note = 'Sparad i offert_mall_text.';
    }
    if (trim($body) !== '') {
        flow_notiser_save_body($id, $body, $who);
    }
    if (!$hasPdf) {
        if (trim($body) === '') {
            throw new InvalidArgumentException('Texten är tom.');
        }
        return $note;
    }
    flow_notiser_save_pdf($id, $bytes, $who, (string) ($file['name'] ?? ''));
    return 'Sparad.';
}

/**
 * Förhandsvisning byter cid-bilder till data-URI av samma filer som utskicket.
 *
 * @param list<array<string, mixed>> $atts
 */
function flow_notiser_cid_till_data(string $html, array $atts): string
{
    foreach ($atts as $att) {
        if (!is_array($att)) {
            continue;
        }
        $cid = (string) ($att['content_id'] ?? '');
        $bytes = (string) ($att['content'] ?? '');
        $mime = (string) ($att['content_type'] ?? '');
        if ($cid === '' || $bytes === '' || $mime === '') {
            continue;
        }
        $html = str_replace(
            'src="cid:' . $cid . '"',
            'src="data:' . $mime . ';base64,' . base64_encode($bytes) . '"',
            $html
        );
    }

    return $html;
}

/** Vilken PDF utskicket bifogar för Huvudkontor-sol. Funktionen läser bara. */
function flow_notiser_sol_hq_pdf_rad(): string
{
    $repo = function_exists('flow_auto_sol_hq_repo_pdf') && flow_auto_sol_hq_repo_pdf();
    $loaded = flow_notiser_quote_pdf_load('sol_hq');
    $bytes = (string) ($loaded['bytes'] ?? '');
    $sqlRaw = '';
    $meta = flow_notiser_store_read()['pdf']['sol_hq'] ?? null;
    if (is_array($meta) && (string) ($meta['bytes_b64'] ?? '') !== '') {
        $decoded = base64_decode((string) $meta['bytes_b64'], true);
        $sqlRaw = is_string($decoded) ? $decoded : '';
    }
    if ($bytes === '') {
        return 'Ingen PDF skulle bifogas.';
    }
    $soloSender = flow_company_signer('hq')['email'] ?: 'solsäljaren';
    $line = ((string) ($loaded['name'] ?? '') !== '' ? (string) $loaded['name'] : 'offert.pdf')
        . ' · ' . flow_notiser_bytes_label(strlen($bytes))
        . ' · ' . hash('sha256', $bytes);
    if ($repo) {
        $path = function_exists('flow_auto_quote_pdf_file') ? flow_auto_quote_pdf_file('sol_hq') : '';
        $line .= ' · ' . ($path !== '' ? $path : 'repo-PDF') . '. Avsändaren är ' . $soloSender . ', så SQL-bytes och data/inkorg/offert/sol_hq.pdf hoppas över.';
        if ($sqlRaw !== '' && hash('sha256', $sqlRaw) !== hash('sha256', $bytes)) {
            $line .= ' SQL har en annan PDF på ' . flow_notiser_bytes_label(strlen($sqlRaw))
                . ' (' . hash('sha256', $sqlRaw) . ') som inte bifogas.';
        }
    } else {
        $fromSql = $sqlRaw !== '' && hash('sha256', $sqlRaw) === hash('sha256', $bytes);
        $line .= $fromSql
            ? ' · SQL pdf.sol_hq.bytes_b64. Avsändaren är inte ' . $soloSender . '.'
            : ' · ' . flow_notiser_disk_path('sol_hq') . '. Avsändaren är inte ' . $soloSender . ' och SQL-bytes saknas.';
    }

    return $line;
}

/**
 * Förhandsvisning av Huvudkontor-sol med samma bildbyte och samma PDF som utskicket.
 *
 * @return array{html:string,pdf:string}
 */
function flow_notiser_sol_hq_preview(string $body, string $mallId = ''): array
{
    $hello = 'Hej Anna,';
    $text = str_replace(['{{HELLO}}', '{{NAMN}}'], [$hello, 'Anna'], str_replace("\r\n", "\n", $body));
    $rest = (string) preg_replace('/^(\{\{HELLO\}\}|Hej[^\n]*)\n+/u', '', $text, 1);
    $text = $hello . "\n\n" . ltrim($rest);
    $html = function_exists('flow_auto_quote_html')
        ? flow_auto_quote_html($text, 'hq', [], false)
        : nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    [$html, $atts] = function_exists('flow_auto_sol_hq_photos') ? flow_auto_sol_hq_photos($html, []) : [$html, []];
    $html = flow_notiser_cid_till_data($html, $atts);
    if (function_exists('flow_offert_mall_exempel_html')) {
        $html = flow_offert_mall_exempel_html($html, 'hq', 'sol', 'sol_hq');
    }

    $pdf = flow_notiser_sol_hq_pdf_rad();
    if ($mallId !== '' && function_exists('flow_offert_mall_amne_bilagor')) {
        // Fynd 29: samma bilagor som utskicket när mallen har egna filer.
        $mall = flow_offert_mall_amne_bilagor($mallId, '', $hello, 'Anna');
        if ($mall['bilagor'] !== null) {
            $pdf = $mall['pdf'] ? flow_offert_mall_bilagor_rad($mall['bilagor']) : 'Ingen PDF skulle bifogas.';
        }
    }

    return ['html' => $html, 'pdf' => $pdf];
}

/** PDF-rad för batteri och elbilsladdare: mallens egna bilagor när de finns (fynd 29), annars standard-PDF:en. */
function flow_notiser_mall_pdf_rad(string $mallId, string $key): string
{
    if (function_exists('flow_offert_mall_amne_bilagor')) {
        $mall = flow_offert_mall_amne_bilagor($mallId, '', 'Hej Anna,', 'Anna');
        if ($mall['bilagor'] !== null) {
            return $mall['pdf'] ? flow_offert_mall_bilagor_rad($mall['bilagor']) : 'Ingen PDF skulle bifogas.';
        }
    }
    $notice = function_exists('flow_offert_mall_post') ? flow_offert_mall_post($mallId) : null;
    $nid = is_array($notice) && function_exists('flow_offert_mall_notis_id') ? flow_offert_mall_notis_id($notice) : '';
    $saved = $nid !== '' ? flow_notiser_active_body($nid) : '';
    $bytes = '';
    $name = '';
    if ($saved !== '') {
        $loaded = flow_notiser_quote_pdf_load($key);
        $bytes = (string) ($loaded['bytes'] ?? '');
        $name = flow_filnamn_utf8((string) ($loaded['name'] ?? ''));
    }
    if ($bytes === '' && function_exists('flow_auto_quote_pdf_file')) {
        $path = flow_auto_quote_pdf_file($key);
        if ($path !== '' && is_file($path)) {
            $file = file_get_contents($path);
            $bytes = is_string($file) ? $file : '';
            if ($name === '' && function_exists('flow_auto_pdf_name')) {
                $name = flow_auto_pdf_name($key);
            }
        }
    }
    if (str_starts_with($key, 'laddbox') && function_exists('flow_auto_pdf_name')) {
        $name = flow_auto_pdf_name($key);
    }
    if ($bytes === '' || !str_starts_with($bytes, '%PDF')) {
        return 'Ingen PDF skulle bifogas.';
    }

    return ($name !== '' ? $name : 'offert.pdf') . ' · ' . flow_notiser_bytes_label(strlen($bytes)) . ' · ' . hash('sha256', $bytes);
}

function flow_notiser_decorate(array $row): array
{
    $id = (string) ($row['id'] ?? '');
    $item = flow_notiser_store_read()['items'][$id] ?? null;
    $mallId = function_exists('flow_offert_mall_id_fran_notis') ? flow_offert_mall_id_fran_notis($id) : '';
    $innehall = $mallId !== '' && function_exists('flow_offert_mall_innehall') ? flow_offert_mall_innehall($mallId) : null;
    $innehallSource = is_array($innehall) ? (string) ($innehall['source'] ?? '') : '';
    $innehallWins = $innehallSource === 'offert_mall_text'
        || $innehallSource === 'notiser/mallar.json'
        || ($innehallSource === 'standard' && function_exists('flow_offert_mall_aterstalld') && flow_offert_mall_aterstalld($mallId));
    if (is_array($innehall) && $innehallWins && trim((string) ($innehall['body'] ?? '')) !== '') {
        $row['body'] = trim((string) $innehall['body']);
        $row['source'] = (string) $innehall['source'];
        $problems = array_values(array_filter(
            array_map('strval', (array) ($row['problems'] ?? [])),
            static fn(string $problem): bool => $problem !== 'mall saknas'
        ));
        $row['problems'] = $problems;
    } elseif (is_array($item) && trim((string) ($item['body'] ?? '')) !== '') {
        $row['body'] = trim((string) $item['body']);
        $row['source'] = 'notiser/mallar.json';
        $problems = array_values(array_filter(
            array_map('strval', (array) ($row['problems'] ?? [])),
            static fn(string $problem): bool => $problem !== 'mall saknas'
        ));
        $row['problems'] = $problems;
    }
    if (is_array($item)) {
        $row['updated_by'] = (string) ($item['updated_by'] ?? '');
        $row['updated_at'] = (string) ($item['updated_at'] ?? '');
        $row['can_restore'] = array_key_exists('previous', $item);
    }
    if (!array_key_exists('editable', $row)) {
        $row['editable'] = in_array($id, flow_notiser_editable_ids(), true);
    }
    if ($id === 'offert-sol-hq-kopt' || $id === 'offert-sol-hq-eget') {
        $preview = flow_notiser_sol_hq_preview((string) ($row['body'] ?? ''), $mallId);
        $row['preview_html'] = $preview['html'];
        $row['preview_pdf'] = $preview['pdf'];
        if ($mallId !== '' && function_exists('flow_offert_mall_amne_bilagor') && ($post = flow_offert_mall_post($mallId)) !== null) {
            $row['preview_subject'] = flow_offert_mall_amne_bilagor($mallId, (string) $post['subject'], 'Hej Anna,', 'Anna')['subject'];
        }
    } elseif ($mallId !== '' && function_exists('flow_offert_mall_post') && function_exists('flow_offert_mall_render_visning')) {
        $post = flow_offert_mall_post($mallId);
        if (is_array($post)) {
            $exempel = function_exists('flow_offert_mall_exempel_person')
                ? flow_offert_mall_exempel_person((string) ($post['company'] ?? ''))
                : ['hello' => 'Hej Anna,', 'first' => 'Anna'];
            $row['preview_html'] = flow_offert_mall_render_visning(
                (string) ($row['body'] ?? ''),
                (string) ($exempel['hello'] ?? 'Hej Anna,'),
                (string) ($exempel['first'] ?? 'Anna'),
                (string) ($post['company'] ?? ''),
                (string) ($post['key'] ?? '')
            );
            $row['preview_pdf'] = flow_notiser_mall_pdf_rad($mallId, (string) ($post['key'] ?? ''));
            if (function_exists('flow_offert_mall_amne_bilagor')) {
                $row['preview_subject'] = flow_offert_mall_amne_bilagor($mallId, (string) $post['subject'], 'Hej Anna,', 'Anna')['subject'];
            }
        }
    }
    $pdfKey = flow_notiser_pdf_key_for($id);
    if ($pdfKey !== '') {
        $row['pdf_key'] = $pdfKey;
        $pdf = flow_notiser_store_read()['pdf'][$pdfKey] ?? null;
        if (is_array($pdf)) {
            $row['pdf_updated_by'] = (string) ($pdf['updated_by'] ?? '');
            $row['pdf_updated_at'] = (string) ($pdf['updated_at'] ?? '');
            $row['pdf_can_restore'] = flow_notiser_pdf_can_restore($pdfKey, $pdf);
        }
    }
    return $row;
}

/** Id:n som har en på/av-knapp. Saknad rad i SQL betyder på. */
function flow_notiser_switch_ids(): array
{
    $ids = flow_notiser_editable_ids();
    $ids[] = 'sms-sol-branch';
    // Demons mallar har på/av i samma tabell. Utan det läser brytaren fel och toggeln avvisas.
    $ids = array_merge($ids, flow_demo_notiser_ids());
    return array_values(array_unique($ids));
}

function flow_notiser_booking_notice_id(array $row, string $kind): string
{
    $job = function_exists('flow_booking_job_type') ? flow_booking_job_type($row) : (string) ($row['job_type'] ?? '');
    if (!in_array($job, ['laddbox', 'batteri', 'sol', 'service'], true)) {
        $job = 'service';
    }
    $company = function_exists('flow_notiser_booking_company') ? flow_notiser_booking_company($row) : flow_company_fallback();
    $prefix = $kind === 'sms' ? 'sms' : 'bekraft';
    return $prefix . '-' . $job . '-' . $company;
}

function flow_notiser_quote_notice_id(string $offer, string $company, string $variant, bool $splitSol): string
{
    if ($splitSol && $offer === 'sol' && in_array($company, ['hq', 'branch'], true) && ($variant === 'kopt' || $variant === 'eget')) {
        return 'offert-sol-' . $company . '-' . $variant;
    }
    return 'offert-' . $offer . '-' . $company;
}

function flow_notiser_switch_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    return $store instanceof FlowPdoStore ? $store->pdo() : null;
}

/** @return array<string, bool> id => på */
function flow_notiser_switch_map(bool $reload = false): array
{
    static $maps = []; // fas 4: per kund, ticken byter kund i samma process
    $tenant = flow_tenant_param();
    if ($reload) {
        unset($maps[$tenant]);
    }
    if (isset($maps[$tenant])) {
        return $maps[$tenant];
    }
    $map = [];
    $pdo = flow_notiser_switch_pdo();
    if (!$pdo instanceof PDO) {
        return $map;
    }
    try {
        foreach (flow_notis_repo($pdo)->switchRows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['notis_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $map[$id] = (int) ($row['enabled'] ?? 1) === 1;
        }
    } catch (Throwable) {
        $map = [];
    }

    return $maps[$tenant] = $map;
}

function flow_notiser_is_on(string $id): bool
{
    $id = trim($id);
    if ($id === '' || !in_array($id, flow_notiser_switch_ids(), true)) {
        return true;
    }
    $map = flow_notiser_switch_map();
    if (!array_key_exists($id, $map)) {
        return true;
    }
    return $map[$id];
}

function flow_notiser_set_enabled(string $id, bool $on, string $who): void
{
    $id = trim($id);
    if (!in_array($id, flow_notiser_switch_ids(), true)) {
        throw new InvalidArgumentException('Den notisen finns inte.');
    }
    $pdo = flow_notiser_switch_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Notisens på/av sparas i SQL.');
    }
    $who = trim($who);
    if (strlen($who) > 191) {
        $who = substr($who, 0, 191);
    }
    $now = date('Y-m-d H:i:s');
    $enabled = $on ? 1 : 0;
    $driver = function_exists('flow_driver') ? flow_driver() : 'sqlite';
    flow_notis_repo($pdo)->upsertSwitch($id, $enabled, $now, $who, $driver);
    flow_notiser_switch_map(true);
    flow_notiser_catalog_forget();
}

/**
 * Sparar tidpunkten för ett försök. Testkopior markeras is_test och räknas inte som kundutskick.
 * Skriver inte om utskicket misslyckas att spara: själva mejlet är redan avgjort.
 */
function flow_notiser_record_send(string $id, bool $ok, bool $test = false, string $why = '', ?string $at = null): void
{
    $id = trim($id);
    if ($id === '' || !in_array($id, flow_notiser_switch_ids(), true)) {
        return;
    }
    if (!function_exists('flow_store') || !function_exists('flow_ensure_notis_sends')) {
        return;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    $moment = $at !== null && trim($at) !== '' ? flow_notiser_moment($at) : null;
    if (!$moment instanceof DateTimeImmutable) {
        $moment = new DateTimeImmutable('now', flow_notiser_zone());
    }
    if (!$moment instanceof DateTimeImmutable) {
        return;
    }
    $stamp = $moment->setTimezone(flow_notiser_zone())->format('Y-m-d H:i:s');
    $why = flow_notiser_safe_why($why);
    $prev = $GLOBALS['_FLOW_NOTIS_SEND_DDL'] ?? null;
    $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = 1;
    try {
        $pdo = $store->pdo();
        $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_notis_sends($pdo, $driver);
        flow_notis_repo($pdo)->insertSend($id, $stamp, $ok ? 1 : 0, $test ? 1 : 0, $why);
        flow_notiser_catalog_forget();
    } catch (Throwable) {
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_NOTIS_SEND_DDL']);
        } else {
            $GLOBALS['_FLOW_NOTIS_SEND_DDL'] = $prev;
        }
    }
}

/**
 * Central grind för utskick till slutkund. Avstängd notis anropar inte $send.
 *
 * @return array<string, mixed>
 */
function flow_notiser_send(string $id, callable $send): array
{
    if (!flow_notiser_is_on($id)) {
        return [
            'ok' => false,
            'skipped' => true,
            'sent' => false,
            'error' => null,
            'reason' => 'notis-av',
            'path' => 'notis-av',
            'id' => '',
        ];
    }
    $result = $send();
    if (!is_array($result)) {
        $result = ['ok' => false, 'skipped' => false, 'error' => 'Utskicket svarade fel.', 'reason' => 'error'];
    }
    if (empty($result['skipped']) && empty($result['queued'])) {
        $sentOk = !empty($result['ok']) || !empty($result['sent']);
        $why = $sentOk ? '' : (string) ($result['error'] ?? $result['reason'] ?? '');
        flow_notiser_record_send($id, $sentOk, false, $why);
    }
    return $result;
}
