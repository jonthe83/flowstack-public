<?php

declare(strict_types=1);

/**
 * Status, mejl som är tvillingar och tråd-vyns meddelanden.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_statuses(): array
{
    return ['open' => 'Öppen', 'waiting_customer' => 'Väntar på kund', 'waiting_supplier' => 'Väntar på leverantör', 'closed' => 'Stängd'];
}

/** Trådvyns tre statusar. Lagrade värden ligger kvar tills någon sparar. */
function flow_inkorg_status_faces(): array
{
    return ['open' => 'Öppen', 'parked' => flow_copy('Parkerad', 'Pausad'), 'closed' => 'Stängd'];
}

/** Väntar på kund visas som Stängd. Väntar på leverantör visas som Parkerad. */
function flow_inkorg_status_face(string $stored): string
{
    return match ($stored) {
        'waiting_supplier' => 'parked',
        'waiting_customer', 'closed' => 'closed',
        default => 'open',
    };
}

/** Visningsbricka: Öppen, Parkerad (med datum) eller Stängd. */
function flow_inkorg_status_chip(array $thread): array
{
    $face = flow_inkorg_status_face((string) ($thread['status'] ?? 'open'));
    $label = flow_inkorg_status_faces()[$face] ?? 'Öppen';
    if ($face === 'parked') {
        $raw = flow_inkorg_park_until($thread);
        $ts = $raw !== '' ? strtotime($raw) : false;
        if ($ts !== false) {
            $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
            $label .= ' till ' . (int) date('j', $ts) . ' ' . $mon[(int) date('n', $ts) - 1];
        }
    }

    return [
        'face' => $face,
        'label' => $label,
        'class' => $face === 'parked' ? 'ix-s-park' : ($face === 'closed' ? 'ix-s-closed' : 'ix-s-open'),
    ];
}

function flow_inkorg_status_from_face(string $face): string
{
    return match ($face) {
        'open' => 'open',
        'parked' => 'waiting_supplier',
        'closed' => 'closed',
        default => throw new InvalidArgumentException('Okänd status.'),
    };
}

/** Datumet en parkering ska öppnas igen. Ogiltigt eller tomt datum nekas. */
function flow_inkorg_park_date(string $raw): string
{
    $raw = trim($raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
        throw new InvalidArgumentException(flow_copy('Parkerad kräver ett datum.', 'Pausad kräver ett datum.'));
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone('Europe/Stockholm'));
    $errors = DateTimeImmutable::getLastErrors();
    $bad = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
    if (!$dt instanceof DateTimeImmutable || $bad || $dt->format('Y-m-d') !== $raw) {
        throw new InvalidArgumentException(flow_copy('Parkerad kräver ett datum.', 'Pausad kräver ett datum.'));
    }

    return $dt->format('Y-m-d');
}

/** Skräp och Support är typer. De visas inte som valbara etiketter. */
function flow_inkorg_tag_selectable(string $id): bool
{
    return !in_array($id, ['skrap', 'support'], true);
}

function flow_inkorg_body_norm(string $text): string
{
    $text = mb_strtolower(trim(strip_tags($text)));
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return trim($text);
}

/** Samma mejl, inte ett senare svar som råkar ha samma ämne. */
function flow_inkorg_body_same_mail(string $a, string $b): bool
{
    $na = flow_inkorg_body_norm($a);
    $nb = flow_inkorg_body_norm($b);
    if ($na === '' || $nb === '') {
        return false;
    }
    if ($na === $nb) {
        return true;
    }
    $short = mb_strlen($na) <= mb_strlen($nb) ? $na : $nb;
    $long = mb_strlen($na) <= mb_strlen($nb) ? $nb : $na;
    if (!str_starts_with($long, $short)) {
        return false;
    }

    return mb_strlen($long) - mb_strlen($short) <= 80;
}

/** @param array<string, mixed> $stored @param array<string, mixed> $incoming */
function flow_inkorg_ingest_same_mail(array $stored, array $incoming): bool
{
    return flow_inkorg_body_same_mail((string) ($stored['body'] ?? ''), (string) ($incoming['body'] ?? ''));
}

function flow_inkorg_thread_has_same_mail(string $tid, string $body): bool
{
    if ($tid === '' || trim($body) === '') {
        return false;
    }
    foreach (flow_inkorg_messages() as $m) {
        if (!is_array($m) || (string) ($m['thread_id'] ?? '') !== $tid) {
            continue;
        }
        if (flow_inkorg_body_same_mail($body, (string) ($m['body'] ?? ''))) {
            return true;
        }
    }

    return false;
}

/**
 * Samma lagrade mejl (samma Message-ID och samma text, eller HS-tvilling inom 20 minuter).
 * Ett nytt svar med annat innehåll behålls även om Message-ID krockar.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_inkorg_messages_are_twins(array $a, array $b): bool
{
    $ida = trim((string) ($a['message_id'] ?? ''), "<> \t");
    $idb = trim((string) ($b['message_id'] ?? ''), "<> \t");
    $sameBody = flow_inkorg_body_same_mail((string) ($a['body'] ?? ''), (string) ($b['body'] ?? ''));
    if ($ida !== '' && $ida === $idb) {
        return $sameBody;
    }
    if (!$sameBody) {
        return false;
    }
    $fa = mb_strtolower((string) ($a['from'] ?? ''));
    $fb = mb_strtolower((string) ($b['from'] ?? ''));
    if ($fa === '' || $fa !== $fb) {
        return false;
    }
    $ta = strtotime((string) ($a['received_at'] ?? '')) ?: 0;
    $tb = strtotime((string) ($b['received_at'] ?? '')) ?: 0;

    return $ta > 0 && $tb > 0 && abs($ta - $tb) <= 1200;
}

/**
 * @param list<array<string, mixed>> $msgs
 * @return list<array<string, mixed>>
 */
function flow_inkorg_thread_messages_distinct(array $msgs): array
{
    $out = [];
    foreach ($msgs as $m) {
        if (!is_array($m)) {
            continue;
        }
        $replaced = false;
        foreach ($out as $i => $prev) {
            if (!flow_inkorg_messages_are_twins($prev, $m)) {
                continue;
            }
            if (strcmp((string) ($m['received_at'] ?? ''), (string) ($prev['received_at'] ?? '')) >= 0) {
                $out[$i] = $m;
            }
            $replaced = true;
            break;
        }
        if (!$replaced) {
            $out[] = $m;
        }
    }

    return array_values($out);
}

/**
 * Trådvyn tål saknad kontakt, produkt och påminnelse: null blir tomma fält.
 *
 * @param array<string, mixed> $open
 * @return array{last: array<string, mixed>, first: array<string, mixed>, messages: list<array<string, mixed>>, drafts: list<array<string, mixed>>, tags: list<string>, subject: string}
 */
function flow_inkorg_thread_view_bag(array $open): array
{
    $last = is_array($open['last'] ?? null) ? $open['last'] : [];
    $first = is_array($open['first'] ?? null) ? $open['first'] : [];
    $messages = [];
    foreach (is_array($open['messages'] ?? null) ? $open['messages'] : [] as $m) {
        if (is_array($m)) {
            $messages[] = $m;
        }
    }
    $drafts = [];
    foreach (is_array($open['drafts'] ?? null) ? $open['drafts'] : [] as $d) {
        if (!is_array($d)) {
            continue;
        }
        $cc = [];
        foreach (is_array($d['cc'] ?? null) ? $d['cc'] : [] as $one) {
            if (is_scalar($one) && (string) $one !== '') {
                $cc[] = (string) $one;
            }
        }
        $drafts[] = [
            'id' => (string) ($d['id'] ?? ''),
            'kind' => (string) ($d['kind'] ?? ''),
            'state' => (string) ($d['state'] ?? ''),
            'author' => (string) ($d['author'] ?? ''),
            'created_at' => (string) ($d['created_at'] ?? ''),
            'body' => (string) ($d['body'] ?? ''),
            'from' => (string) ($d['from'] ?? ''),
            'to' => (string) ($d['to'] ?? ''),
            'source' => (string) ($d['source'] ?? ''),
            'status_after' => (string) ($d['status_after'] ?? ''),
            'cc' => $cc,
        ] + $d;
    }
    $tags = [];
    foreach (is_array($open['tags'] ?? null) ? $open['tags'] : [] as $tag) {
        if (is_scalar($tag) && (string) $tag !== '') {
            $tags[] = (string) $tag;
        }
    }
    $subject = trim((string) ($first['subject'] ?? ''));
    $customSubject = function_exists('flow_inkorg_custom_subject_clean') ? flow_inkorg_custom_subject_clean((string) ($open['custom_subject'] ?? '')) : '';
    if ($customSubject !== '') {
        $subject = $customSubject;
    }

    return [
        'last' => $last,
        'first' => $first,
        'messages' => $messages,
        'drafts' => $drafts,
        'tags' => $tags,
        'subject' => $subject !== '' ? $subject : '(ingen rubrik)',
    ];
}

/**
 * Meddelandetext för trådvyn som aldrig kastar. Vid fel: ren text och degraded=true.
 *
 * @param array<string, mixed> $msg
 * @param list<string> $older
 * @return array{clean: string, raw: string, degraded: bool}
 */
function flow_inkorg_open_message_text_safe(array $msg, bool $latest, array $older = [], string $level = 'mellan'): array
{
    try {
        if (function_exists('flow_inkorg_open_message_text')) {
            $shown = flow_inkorg_open_message_text($msg, $latest, $older, $level);

            return [
                'clean' => (string) ($shown['clean'] ?? ''),
                'raw' => (string) ($shown['raw'] ?? ''),
                'degraded' => false,
            ];
        }
        $body = (string) ($msg['body'] ?? '');

        return ['clean' => $body, 'raw' => $body, 'degraded' => false];
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'ix_msg_text ' . $e::class, ['no_webhook' => true]);
        }
        $plain = flow_inkorg_plain_text_fallback((string) ($msg['body'] ?? ''));

        return ['clean' => $plain, 'raw' => $plain, 'degraded' => true];
    }
}

/** Ren text ur en kropp, utan HTML och utan ogiltig kodning. Kastar aldrig. */
function flow_inkorg_plain_text_fallback(string $body): string
{
    $body = substr($body, 0, 20000);
    try {
        $text = function_exists('flow_inkorg_html_to_text') ? flow_inkorg_html_to_text($body) : $body;
    } catch (Throwable) {
        $text = $body;
    }
    $text = strip_tags($text);
    $clean = false;
    if (function_exists('iconv')) {
        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
    } elseif (function_exists('mb_scrub')) {
        $clean = mb_scrub($text, 'UTF-8');
    } elseif (function_exists('mb_convert_encoding')) {
        $clean = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    // Misslyckas rensningen används texten som den är; anroparens htmlspecialchars (ENT_SUBSTITUTE) skyddar.
    return trim(is_string($clean) ? $clean : $text);
}

/**
 * Reservvy när ix_render kastat och tråden är laddad (ix_part thread eller all). Loggar utan kundtext,
 * tömmer ev. delutskrift och lämnar ett nytt buffertlager med den förenklade vyn. Returnerar false när
 * $open inte är en array (anroparen visar då sitt vanliga fel).
 *
 * @param mixed $open
 */
function flow_inkorg_thread_catch_fallback(Throwable $e, mixed $open, string $subject): bool
{
    if (!is_array($open)) {
        return false;
    }
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'ix_render ' . $e::class . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ' (reservvy)', ['no_webhook' => true]);
    }
    ob_start();
    echo flow_inkorg_thread_fallback_html($open, $subject);

    return true;
}

/**
 * Förenklad trådvy när den vanliga renderingen kastat: ämne, avsändare och meddelanden som ren text.
 *
 * @param array<string, mixed> $open
 */
function flow_inkorg_thread_fallback_html(array $open, string $subject = ''): string
{
    $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $msgs = is_array($open['messages'] ?? null) ? $open['messages'] : [];
    $subject = trim($subject);
    if ($subject === '') {
        $first = is_array($open['first'] ?? null) ? $open['first'] : [];
        $subject = trim((string) ($first['subject'] ?? ''));
    }
    if ($subject === '') {
        $subject = '(ingen rubrik)';
    }
    $html = '<div class="ix-cmain"><h1 class="ix-h1">' . $esc($subject) . '</h1>'
        . '<p class="ix-muted" role="status">Visningen är förenklad.</p><div class="ix-thread ix-readreply"><div class="ix-msgs">';
    $n = 0;
    foreach ($msgs as $m) {
        if (!is_array($m) || $n++ >= 50) {
            continue;
        }
        $from = trim((string) ($m['from'] ?? ''));
        $html .= '<article class="ix-msg"><div class="ix-mh"><span class="ix-t16">' . $esc($from) . '</span></div>'
            . '<div class="ix-body ix-clean">' . $esc(flow_inkorg_plain_text_fallback((string) ($m['body'] ?? ''))) . '</div></article>';
    }

    return $html . '</div></div></div>';
}

/** ix_part=thread fångar felet, skriver fellogg och lämnar en kod utan kundtext. */
function flow_inkorg_thread_part_fail(Throwable $e, string $code): never
{
    $code = strtolower((string) preg_replace('/[^a-z0-9_]/', '', $code));
    if ($code === '') {
        $code = 'ix_render';
    }
    $file = $e->getFile();
    $base = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__, 2);
    if ($file !== '' && str_starts_with($file, $base)) {
        $file = ltrim(substr($file, strlen($base)), '/');
    }
    $where = ($file !== '' ? $file : 'inkorg') . ':' . $e->getLine();
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', $code . ' ' . $e::class . ' @ ' . $where, ['no_webhook' => true]);
    }
    if (function_exists('flow_request_release')) {
        flow_request_release();
    }
    // Direktadress index.php?p=inkorg&id=… är en sida. Den får aldrig bli JSON.
    if (!function_exists('flow_inkorg_ix_part') || flow_inkorg_ix_part() !== 'thread') {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!doctype html><meta charset="utf-8"><title>Inkorg</title><p class="empty">Ärendet kunde inte öppnas.</p>';
        exit;
    }
    $out = ['ok' => false, 'diag' => $code, 'html' => ''];
    // Diagnos för admin och öppen demo: bara klass och fil:rad. Meddelande, stack och kundvärden tas aldrig med.
    $gate = (function_exists('flow_is_admin') && flow_is_admin())
        || (function_exists('flow_demo_open_active') && flow_demo_open_active());
    if ($gate) {
        $out['detail'] = ['class' => $e::class, 'at' => $where];
    }
    flow_json($out);
}

/**
 * Meddelanden för trådvyn, senaste överst. Ett senare svar med samma klockslag
 * ligger före det äldre.
 *
 * @param list<array<string, mixed>> $msgs
 * @return list<array<string, mixed>>
 */
function flow_inkorg_thread_view_messages(array $msgs): array
{
    $order = [];
    foreach (array_values($msgs) as $i => $m) {
        if (!is_array($m)) {
            continue;
        }
        $order[(string) ($m['id'] ?? $i)] = $i;
    }
    $rows = flow_inkorg_thread_messages_distinct($msgs);
    usort($rows, static function (array $a, array $b) use ($order): int {
        $cmp = strcmp((string) ($b['received_at'] ?? ''), (string) ($a['received_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }
        $ia = $order[(string) ($a['id'] ?? '')] ?? 0;
        $ib = $order[(string) ($b['id'] ?? '')] ?? 0;

        return $ib <=> $ia;
    });

    return $rows;
}

/** Cache-nyckel för en tråd: senaste mejl, updated_at och tvättens generation. */
function flow_inkorg_thread_rev(array $t): string
{
    $last = is_array($t['last'] ?? null) ? $t['last'] : [];
    $id = (string) ($last['id'] ?? '');
    if ($id === '') {
        $msgs = (array) ($t['messages'] ?? []);
        $end = $msgs === [] ? [] : (array) $msgs[array_key_last($msgs)];
        $id = (string) ($end['id'] ?? '');
    }
    $clean = function_exists('flow_inkorg_clean_rev') ? flow_inkorg_clean_rev() : '';

    return (string) ($t['updated_at'] ?? '') . '|' . $id . '|' . $clean;
}

function flow_inkorg_norm_subject(string $s): string
{
    $s = mb_strtolower(trim($s));
    while (preg_match('/^(re|sv|vs|fw|fwd|vb|aw)\s*:\s*/u', $s)) {
        $s = (string) preg_replace('/^(re|sv|vs|fw|fwd|vb|aw)\s*:\s*/u', '', $s);
    }
    return trim($s);
}

/**
 * Formulär med kundadress: svar på ett känt Message-ID, annars befintlig öppen tråd för samma kundmejl.
 * Stängd tråd ger ett nytt ärende. Inget slås ihop i efterhand.
 *
 * @param array<string, mixed> $msg
 * @param list<array<string, mixed>> $messages
 */
function flow_form_open_thread(array $msg, array $messages): string
{
    if ((string) ($msg['envelope_from'] ?? '') === '') {
        return '';
    }
    $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return '';
    }
    $best = '';
    $bestAt = '';
    foreach ($messages as $m) {
        if (!is_array($m)) {
            continue;
        }
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        if ($from !== $email) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $meta = flow_inkorg_thread_meta($tid);
        if ((string) ($meta['deleted_at'] ?? '') !== '' || !empty($meta['deleted'])) {
            continue;
        }
        if ((string) ($meta['status'] ?? 'open') !== 'open') {
            continue;
        }
        $at = (string) ($m['received_at'] ?? '');
        if ($best === '' || $at >= $bestAt) {
            $best = $tid;
            $bestAt = $at;
        }
    }
    return $best;
}
