<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/senast_kontakt.php';
require_once dirname(__DIR__) . '/utskick/RecipientRepository.php';

/**
 * Tidslinjen på kontaktkortet: mejl, påminnelser, affärer, anteckningar, bokningar och utskick i datumordning. Bara läsning av befintlig data,
 * ingen SQL här (den ligger i repositoryna) och inget skrivs eller skickas. Texten i raderna är obehandlad: vyn måste köra e().
 *
 * Villkoren är samma som kortets moduler (flow_kontakt_module_*), så tidslinjen och modulrutorna säger aldrig emot varandra.
 */

/** Typerna i visningsordning (också ordningen vid lika tid) → knappetikett. */
const FLOW_KONTAKT_TIDSLINJE_TYPER = [
    'mejl' => 'Mejl',
    'paminnelse' => 'Påminnelser',
    'affar' => 'Affärer',
    'esign' => 'E-signering',
    'anteckning' => 'Anteckningar',
    'bokning' => 'Bokningar',
    'utskick' => 'Utskick',
];

/** Antal rader per sida (standard) och tak. */
const FLOW_KONTAKT_TIDSLINJE_N = 30;
const FLOW_KONTAKT_TIDSLINJE_N_MAX = 49;

/** Typerna användaren ser: affärer bara när affärsmodulen finns, esign bara när purchases finns. @return array<string,string> */
function flow_kontakt_tidslinje_typer(): array
{
    $t = FLOW_KONTAKT_TIDSLINJE_TYPER;
    if (!flow_kontakter_affar_on()) {
        unset($t['affar']);
    }
    if (!function_exists('flow_order_repository')) {
        unset($t['esign']);
    }
    if (flow_tenant_param() === 1) { // Flows kort är oförändrat
        unset($t['utskick']);
    }

    return $t;
}

/** Okänd eller otillgänglig typ ger null (alla typer). */
function flow_kontakt_tidslinje_typ(?string $typ): ?string
{
    $typ = trim((string) $typ);

    return isset(flow_kontakt_tidslinje_typer()[$typ]) ? $typ : null;
}

/** Markör «visa äldre»: typ|tid|id. Ogiltig markör ger null (första sidan). */
function flow_kontakt_tidslinje_markor_lasa(?string $fore): ?array
{
    if ($fore === null || preg_match('/\A(mejl|paminnelse|affar|esign|anteckning|bokning|utskick)\|(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([^|\x00-\x1f]{1,191})\z/u', $fore, $m) !== 1) {
        return null;
    }

    return ['typ' => $m[1], 'at' => $m[2], 'id' => $m[3]];
}

/** Markören för en rad (typ, at, id). */
function flow_kontakt_tidslinje_markor(array $ev): string
{
    return $ev['typ'] . '|' . $ev['at'] . '|' . $ev['id'];
}

/**
 * Markören som en källa ska läsa efter: rader som redan visats (före markören i ordningen tid fallande, typordning, id fallande) hoppas över.
 *
 * @param array{typ:string,at:string,id:string}|null $m
 * @return array{at:string,id:?string,incl:bool}|null
 */
function flow_kontakt_tidslinje_markor_for(?array $m, string $typ): ?array
{
    if ($m === null) {
        return null;
    }
    $rank = array_flip(array_keys(FLOW_KONTAKT_TIDSLINJE_TYPER));

    if ($rank[$typ] === $rank[$m['typ']]) {
        return ['at' => $m['at'], 'id' => $m['id'], 'incl' => false];
    }

    // Typer före markörens typ vid lika tid är redan visade; typer efter den kommer sedan.
    return ['at' => $m['at'], 'id' => null, 'incl' => $rank[$typ] > $rank[$m['typ']]];
}

/** Första raden, kortad. */
function flow_kontakt_tidslinje_kort(string $text, int $max = 140): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

    return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
}

/**
 * Händelserna för kontakten, nyast först. Null när kontakten inte finns, tillhör en annan kund eller ett bolag användaren inte ser
 * (samma kontroll som kortet, flow_kontakt_get): aldrig data för en kontakt man inte får öppna.
 *
 * $typ: en av flow_kontakt_tidslinje_typer() eller null (alla). $fore: markör från ett tidigare svar ('next'). $n: rader per sida (1..49).
 * Högst en fråga per källa för sidan (n+1 rader var), plus fem för «Senast i kontakt» på första sidan; ingen fråga i loop.
 * En källa som kastar (saknad tabell) hoppas över.
 *
 * @return array{typ:?string,typer:array<string,string>,rows:list<array<string,mixed>>,next:?string,senast:?array{at:string,typ:string}}|null
 *   rows: typ, id, at (Y-m-d H:i:s), title, sub, href ('' = ingen länk), done (påminnelse klar). next: markör eller null när det inte finns fler.
 */
function flow_kontakt_tidslinje(PDO $pdo, string $cid, ?string $typ = null, ?string $fore = null, int $n = FLOW_KONTAKT_TIDSLINJE_N): ?array
{
    $cid = trim($cid);
    if ($cid === '' || !function_exists('flow_kontakt_get') || flow_kontakt_get($cid) === null) {
        return null;
    }
    flow_kontakt_senast_load();
    if (!function_exists('flow_deal_step_label')) {
        require_once dirname(__DIR__) . '/deals/domain.php';
    }
    $n = max(1, min(FLOW_KONTAKT_TIDSLINJE_N_MAX, $n));
    $typ = flow_kontakt_tidslinje_typ($typ);
    $marker = flow_kontakt_tidslinje_markor_lasa($fore);
    $typer = array_keys($typ !== null ? [$typ => 1] : flow_kontakt_tidslinje_typer());
    $limit = $n + 1;
    $c = static fn (string $t): ?array => flow_kontakt_tidslinje_markor_for($marker, $t);
    $loaders = [
        'mejl' => static fn (): array => flow_inbox_threads($pdo)->timelineRowsForContact($cid, $c('mejl'), $limit),
        'paminnelse' => static fn (): array => ReminderRepository::timelineRowsForContact($pdo, $cid, $c('paminnelse'), $limit),
        'affar' => static fn (): array => flow_deal_repo($pdo)->timelineRowsForContact($cid, $c('affar'), $limit),
        'esign' => static fn (): array => flow_kontakt_tidslinje_esign($pdo, $cid, $c('esign'), $limit),
        'anteckning' => static fn (): array => flow_kontakt_notes_timeline($pdo, $cid, $c('anteckning'), $limit),
        'bokning' => static fn (): array => flow_booking_repository($pdo)->timelineRowsForContact($cid, $c('bokning'), $limit),
        'utskick' => static fn (): array => UtskickRecipientRepository::on($pdo)->timelineRowsForContact($cid, $c('utskick'), $limit),
    ];
    if (function_exists('flow_pdo_read_budget')) {
        flow_pdo_read_budget($pdo, 700);
    }
    try {
        $events = [];
        foreach ($typer as $t) {
            try {
                $rows = $loaders[$t]();
            } catch (Throwable) {
                continue;
            }
            foreach ($rows as $r) {
                $ev = flow_kontakt_tidslinje_rad($t, $r);
                if ($ev !== null) {
                    $events[] = $ev;
                }
            }
        }
        $senast = $marker === null ? (flow_kontakt_senast_map($pdo, [$cid])[$cid] ?? null) : null;
    } finally {
        if (function_exists('flow_pdo_read_budget_clear')) {
            flow_pdo_read_budget_clear($pdo);
        }
    }
    $rank = array_flip(array_keys(FLOW_KONTAKT_TIDSLINJE_TYPER));
    // Stabil sortering (PHP 8): lika tid och typ behåller databasens ordning (id fallande).
    usort($events, static fn (array $a, array $b): int => [$b['at'], $rank[$a['typ']]] <=> [$a['at'], $rank[$b['typ']]]);
    $more = count($events) > $n;
    $events = array_slice($events, 0, $n);

    return [
        'typ' => $typ,
        'typer' => flow_kontakt_tidslinje_typer(),
        'rows' => $events,
        'next' => $more && $events !== [] ? flow_kontakt_tidslinje_markor($events[count($events) - 1]) : null,
        'senast' => $senast,
    ];
}

/**
 * En databasrad till en händelse. Null för rad utan giltig tid eller id.
 *
 * @param array<string,mixed> $r
 * @return array<string,mixed>|null
 */
function flow_kontakt_tidslinje_rad(string $typ, array $r): ?array
{
    $at = flow_kontakt_senast_norm((string) ($r['ev_at'] ?? ''));
    $id = trim((string) ($r['id'] ?? ''));
    if ($at === '' || $id === '') {
        return null;
    }
    $ev = ['typ' => $typ, 'id' => $id, 'at' => $at, 'title' => '', 'sub' => '', 'href' => '', 'done' => false];
    switch ($typ) {
        case 'mejl':
            $subject = flow_kontakt_module_label((string) ($r['subject'] ?? ''));
            if ($subject === '') {
                $subject = flow_kontakt_module_label((string) ($r['first_subject'] ?? ''));
            }
            $ev['title'] = 'Mejl' . ($subject !== '' ? ': ' . $subject : '');
            $ev['sub'] = flow_kontakt_module_inkorg_status((string) ($r['list_status'] ?? ''));
            $ev['href'] = flow_kontakt_module_url('inkorg', ['id' => $id]);
            break;
        case 'paminnelse':
            $done = trim((string) ($r['completed_at'] ?? '')) !== '';
            $title = flow_kontakt_tidslinje_kort((string) ($r['title'] ?? ''), 120);
            $ev['title'] = ($done ? 'Påminnelse klar' : 'Påminnelse') . ($title !== '' ? ': ' . $title : '');
            $who = trim((string) ($r['assignee'] ?? ''));
            $ev['sub'] = $done ? 'Klar' : 'Öppen' . ($who !== '' ? ' · Tilldelad ' . $who : '');
            $ev['href'] = flow_kontakt_module_url('reminders', ['open' => $id]);
            $ev['done'] = $done;
            break;
        case 'affar':
            $ev['title'] = 'Affär: ' . flow_kontakt_tidslinje_kort((string) ($r['name'] ?? ''), 120);
            $amount = $r['amount_ore'] !== null && $r['amount_ore'] !== '' ? flow_deal_amount_text((int) $r['amount_ore']) . ' · ' : '';
            $ev['sub'] = $amount . flow_deal_step_label((string) ($r['step'] ?? ''), (string) ($r['status'] ?? 'open'));
            $ev['href'] = flow_url('index.php?' . http_build_query(['p' => 'affarer', 'f' => 'all', 'open' => $id]));
            break;
        case 'anteckning':
            $ev['title'] = 'Anteckning';
            $who = trim((string) ($r['author_name'] ?? ''));
            $ev['sub'] = flow_kontakt_tidslinje_kort((string) ($r['body'] ?? '')) . ($who !== '' ? ' · ' . $who : '');
            break;
        case 'esign':
            $signed = trim((string) ($r['signed'] ?? ''));
            $seom = trim((string) ($r['seom'] ?? ''));
            $isSigned = $signed !== '' && $signed !== '0' && $signed !== 'false';
            $status = $isSigned ? 'Signerad' : ($seom !== '' ? 'SEOM: ' . $seom : 'Väntande');
            $ev['title'] = 'E-signering' . ($isSigned ? ' (signerad)' : ' (väntande)');
            $ev['sub'] = $status;
            $ev['href'] = flow_kontakt_module_url('reminders', ['open' => $id]);
            $ev['done'] = $isSigned;
            break;
        case 'bokning':
            $job = flow_kontakt_tidslinje_kort((string) ($r['job_type'] ?? ''), 80);
            $ev['title'] = 'Bokning' . ($job !== '' ? ': ' . $job : '');
            $who = trim((string) ($r['assignee'] ?? ''));
            $ev['sub'] = flow_kontakt_module_booking_status((string) ($r['status'] ?? '')) . ($who !== '' ? ' · ' . $who : '');
            $ev['href'] = flow_kontakt_module_url('bookings', ['open' => $id]);
            break;
        case 'utskick':
            $name = flow_kontakt_tidslinje_kort((string) ($r['campaign_name'] ?? ''), 120);
            $ev['title'] = 'Utskick' . ($name !== '' ? ': ' . $name : '');
            $ev['sub'] = (int) $r['click_count'] > 0 ? 'Skickat · Klickade' : ((int) $r['open_count'] > 0 ? 'Skickat · Öppnade' : 'Skickat · Inte öppnat');
            $ev['href'] = flow_kontakt_module_url('utskick', ['flik' => 'nyhetsbrev', 'vy' => 'statistik', 'id' => (string) $r['campaign_id']]);
            break;
        default:
            return null;
    }

    return $ev;
}

/**
 * E-signeringshändelser (fullmakter) för tidslinjen. Läser purchases med fullmaktsvillkoret.
 * @return list<array<string,mixed>>
 */
function flow_kontakt_tidslinje_esign(PDO $pdo, string $cid, ?array $cursor, int $limit): array
{
    if (!function_exists('flow_order_repository') || !function_exists('flow_kontakt_module_fullmakt_cond')) {
        return [];
    }
    $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $cond = flow_kontakt_module_fullmakt_cond($mysql);
    $token = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_token');
    $signed = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_signed');
    $seom = flow_kontakt_module_json($mysql, 'payload', '$.seom_fullmakt_status');
    $live = flow_order_repository()->liveSql($pdo);
    $cursorSql = '';
    $args = [flow_tenant_param(), $cid];
    if ($cursor !== null) {
        $cursorSql = $cursor['incl']
            ? ' AND (created_at < ? OR (created_at = ? AND reminder_id <= ?))'
            : ' AND (created_at < ? OR (created_at = ? AND reminder_id < ?))';
        $args[] = $cursor['at'];
        $args[] = $cursor['at'];
        if ($cursor['id'] !== null) {
            $args[] = $cursor['id'];
        } else {
            $cursorSql = str_replace(' AND reminder_id <= ?', '', str_replace(' AND reminder_id < ?', '', $cursorSql));
        }
    }
    try {
        $sql = 'SELECT reminder_id AS id, created_at AS ev_at, '
            . $token . ' AS token, ' . $signed . ' AS signed, ' . $seom . ' AS seom '
            . 'FROM purchases WHERE tenant_id = ? AND contact_id = ?' . $live . ' AND (' . $cond . ')' . $cursorSql
            . ' ORDER BY created_at DESC, reminder_id DESC LIMIT ' . max(1, $limit);
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return [];
    }
}

/** Typ → CSS-klass för pricken i tidslinjen. */
function flow_kontakt_tidslinje_dot_cls(string $typ): string
{
    return match ($typ) {
        'mejl' => 'kt-tl-dot-mejl',
        'paminnelse' => 'kt-tl-dot-pam',
        'affar' => 'kt-tl-dot-affar',
        'esign' => 'kt-tl-dot-esign',
        'anteckning' => 'kt-tl-dot-note',
        'bokning' => 'kt-tl-dot-bok',
        'utskick' => 'kt-tl-dot-utskick',
        default => '',
    };
}

/**
 * HTML för tidslinjesidan (fragment, ingen wrapper). Allt escapas med e(). Returnerar HTML-sträng.
 *
 * @param array{typ:?string,typer:array<string,string>,rows:list<array<string,mixed>>,next:?string,senast:?array{at:string,typ:string}} $data
 */
function flow_kontakt_tidslinje_html(array $data, string $cid): string
{
    $html = '';
    // «Senast i kontakt»-raden (bara första sidan).
    if ($data['senast'] !== null) {
        $st = flow_kontakt_senast_text($data['senast']);
        $html .= '<p class="kt-tl-senast' . ($st['red'] ? ' is-red' : '') . '">Senast i kontakt: ' . e($st['text']) . '</p>';
    }
    // Typfilter-knappar.
    $html .= '<nav class="kt-tl-filter" aria-label="Typ">';
    $html .= '<a class="chip' . ($data['typ'] === null ? ' is-on' : '') . '" href="#" data-kt-tl-typ="">Alla</a>';
    foreach ($data['typer'] as $key => $label) {
        $html .= '<a class="chip' . ($data['typ'] === $key ? ' is-on' : '') . '" href="#" data-kt-tl-typ="' . e($key) . '">' . e($label) . '</a>';
    }
    $html .= '</nav>';
    if ($data['rows'] === []) {
        $html .= '<p class="muted kt-tl-empty">Ingen aktivitet.</p>';

        return $html;
    }
    $html .= '<ol class="kt-notes-tl kt-tl">';
    foreach ($data['rows'] as $ev) {
        $dotCls = flow_kontakt_tidslinje_dot_cls($ev['typ']);
        $html .= '<li class="kt-notes-item">';
        $html .= '<span class="kt-notes-dot ' . $dotCls . '"></span>';
        $html .= '<div class="kt-tl-row">';
        if ($ev['href'] !== '') {
            $html .= '<a class="kt-tl-title" href="' . e($ev['href']) . '">' . e($ev['title']) . '</a>';
        } else {
            $html .= '<span class="kt-tl-title">' . e($ev['title']) . '</span>';
        }
        $html .= '<time class="kt-tl-date" datetime="' . e($ev['at']) . '">' . e(flow_kontakt_module_date($ev['at'])) . '</time>';
        $html .= '</div>';
        if (($ev['sub'] ?? '') !== '') {
            $html .= '<p class="kt-tl-sub">' . e($ev['sub']) . '</p>';
        }
        $html .= '</li>';
    }
    $html .= '</ol>';
    if ($data['next'] !== null) {
        $html .= '<a class="crm-more kt-tl-more" href="#" data-kt-tl-more="' . e($data['next']) . '">Visa äldre</a>';
    }

    return $html;
}
