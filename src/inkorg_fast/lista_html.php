<?php

declare(strict_types=1);

/**
 * Listans HTML: initialer, produktnyckel, lista och rad.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Initialer till avataren i listraden: första bokstaven i de två första orden. */
function flow_inkorg_fast_name_initials(string $name): string
{
    $name = trim((string) preg_replace('/[<>"@].*$/u', '', $name));
    $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $out .= mb_strtoupper(mb_substr($part, 0, 1));
    }

    return $out !== '' ? $out : '?';
}

/** Nyckel till produktprickens färg (docs/design.md). Okänd etikett ger ingen prick. */
function flow_inkorg_fast_prod_key(string $label): string
{
    $l = mb_strtolower($label);
    foreach (['sol' => 'sol', 'batteri' => 'batteri', 'elbil' => 'elbil', 'ladd' => 'elbil', 'service' => 'service'] as $needle => $key) {
        if (str_contains($l, $needle)) {
            return $key;
        }
    }

    return '';
}

/**
 * Tomläget i listan för kund (tenant ≥ 2, anropas bara där). Tomt '' för andra vyer: då ritas den gamla raden.
 * Knappen «Nytt ärende» bara i Att göra, och bara när anroparen skickar $showNew (flow_inkorg_show_new_case(), alltså när sidhuvudets knapp finns).
 */
function flow_inkorg_fast_empty_html(string $vyId, bool $showNew = false): string
{
    $canon = in_array($vyId, ['att-gora', 'v-inkorg', 'inkorg', 'vantar', 'v-vantar', 'klart', 'v-historik', 'skrappost'], true)
        ? flow_inkorg_view_canon($vyId)
        : '';
    $texts = [
        'att-gora' => ['Inga ärenden här just nu.', 'Nya mejl och ärenden du skapar kommer hit.'],
        'vantar' => ['Inga ärenden väntar.', 'Ärenden du parkerar ligger här tills du vill ta upp dem igen.'],
        'klart' => ['Inga klara ärenden än.', 'Ärenden du stänger hamnar här, så du kan hitta dem igen.'],
        'skrappost' => ['Ingen skräppost.', 'Mejl från brevlådans skräppostmapp visas här. De räknas aldrig som olästa eller Att göra.'],
    ];
    if ($canon === '' || !isset($texts[$canon])) {
        return '';
    }
    [$title, $hint] = $texts[$canon];
    $btn = $canon === 'att-gora' && $showNew
        ? '<p class="ix-empty-actions"><button type="button" class="chip chip-primary ix-nd-new" onclick="document.getElementById(\'ix-newcase\').showModal()">Nytt ärende</button></p>'
        : '';

    return '<div class="empty ix-empty" data-ix-empty><p><strong>' . e($title) . '</strong></p><p class="ix-empty-hint">' . e($hint) . '</p>' . $btn . '</div>';
}

/**
 * @param list<array<string, mixed>> $rows
 * @param array<string, string> $keep
 */
function flow_inkorg_fast_list_html(array $rows, string $openId, string $me, array $keep, array $staff, int $page, int $pages, int $othersFrom = -1, string $vyId = ''): string
{
    $q = static function (array $over) use ($keep): string {
        $merged = array_merge($keep, $over);

        return e(flow_url('index.php?' . http_build_query(array_filter($merged, static fn($v) => $v !== '' && $v !== null))));
    };
    if ($rows === []) {
        // Kundtext bara för Att göra, Väntar och Klart utan sök eller filter. Resten (och Flow) får den gamla raden.
        $filtered = ($keep['q'] ?? '') !== '' || ($keep['typ'] ?? '') !== '' || ($keep['produkt'] ?? '') !== '' || ($keep['ko'] ?? '') !== '';
        $empty = !$filtered && ($vyId === 'skrappost' || (function_exists('flow_copy_core') && flow_copy_core())) ? flow_inkorg_fast_empty_html($vyId, function_exists('flow_inkorg_show_new_case') && flow_inkorg_show_new_case()) : '';

        return $empty !== '' ? $empty : '<p class="empty">Inget här just nu.</p>';
    }
    if (function_exists('flow_inkorg_list_quote_prefetch')) {
        flow_inkorg_list_quote_prefetch($rows);
    }
    $rows = flow_inkorg_fast_list_places($rows);
    $html = '';
    if ($othersFrom === 0) {
        $html .= '<p class="ix-muted" role="status">Hos andra medarbetare</p>';
    }
    $html .= '<ul class="list ix-items">';
    $rowIndex = 0;
    foreach ($rows as $t) {
        if ($othersFrom > 0 && $rowIndex === $othersFrom) {
            $html .= '</ul><p class="ix-muted" role="status">Hos andra medarbetare</p><ul class="list ix-items">';
        }
        $rowIndex++;
        if (!is_array($t)) {
            continue;
        }
        $unread = flow_inkorg_is_unread($t, $me);
        $on = $openId !== '' && (string) ($t['id'] ?? '') === $openId;
        $subject = function_exists('flow_inkorg_display_subject') ? flow_inkorg_display_subject($t) : (string) ($t['first']['subject'] ?? '');
        $assignee = (string) ($t['assignee'] ?? '');
        $company = (string) ($t['company'] ?? '');
        $locked = $company !== '' && !flow_inkorg_company_manual($company);
        $canClose = !$locked && empty($t['deleted']) && (string) ($t['status'] ?? '') !== 'closed';
        $readLabel = $unread ? 'Läst' : 'Oläst';
        $rev = function_exists('flow_inkorg_thread_rev') ? flow_inkorg_thread_rev($t) : (string) ($t['updated_at'] ?? '');
        $html .= '<li class="item ix-it' . ($unread ? ' is-unread' : '') . ($on ? ' is-on' : '') . '" data-ix-id="' . e((string) ($t['id'] ?? '')) . '" data-ix-rev="' . e($rev) . '" data-ix-status="' . e((string) ($t['status'] ?? 'open')) . '" data-ix-unread="' . ($unread ? '1' : '0') . '" data-ix-close="' . ($canClose ? '1' : '0') . '">';
        $html .= '<div class="ix-under" aria-hidden="true"><span class="ix-under-read">' . $readLabel . '</span>';
        if ($canClose) {
            $html .= '<span class="ix-under-close">Stäng</span>';
        }
        $html .= '</div>';
        $who = flow_inkorg_fast_who($t);
        $assigneeName = $assignee !== '' ? (string) ($staff[$assignee] ?? $assignee) : 'Otilldelad';
        $offerLabel = function_exists('flow_inkorg_stored_offer') && function_exists('flow_inkorg_list_offer_label')
            ? flow_inkorg_list_offer_label(flow_inkorg_stored_offer($t))
            : '';
        $html .= '<a class="item-main ix-face' . ($on ? ' is-on' : '') . '" href="' . $q(['id' => (string) ($t['id'] ?? '')]) . '"' . ($on ? ' aria-current="true"' : '') . '>';
        $html .= '<span class="ix-dot" aria-label="' . ($unread ? 'Oläst' : 'Läst') . '"></span>';
        $html .= '<span class="ix-av32" aria-hidden="true">' . e(flow_inkorg_fast_name_initials($who)) . '</span>';
        $whenIso = (string) ($t['updated_at'] ?? '');
        if ($whenIso === '') {
            $whenIso = (string) ($t['mail_at'] ?? '');
        }
        if ($whenIso === '') {
            $last = is_array($t['last'] ?? null) ? $t['last'] : [];
            $whenIso = (string) ($last['received_at'] ?? '');
        }
        $html .= '<div class="ix-card-copy">';
        $html .= '<div class="ix-l1"><span class="ix-nm">' . e($who !== '' ? $who : '(okänd)') . '</span>';
        $html .= '<span class="ix-dt">' . e(flow_inkorg_list_time($whenIso)) . '</span></div>';
        $place = flow_inkorg_fast_place_line((string) ($t['_list_street'] ?? ''), (string) ($t['_list_city'] ?? ''));
        if ($place !== '') {
            $html .= '<div class="ix-addr">' . e($place) . '</div>';
        }
        $html .= '<div class="ix-l2">';
        if ($offerLabel !== '') {
            $html .= '<span class="ix-prod" data-prod="' . e(flow_inkorg_fast_prod_key($offerLabel)) . '" data-ix-product>' . e($offerLabel) . '</span>';
        }
        if (function_exists('flow_ikk_account_chip_html')) {
            $html .= flow_ikk_account_chip_html($t);
        }
        $html .= '<span class="ix-sub">' . e($subject !== '' ? $subject : '(ingen rubrik)') . '</span></div>';
        if (function_exists('flow_ikk_waiting_html')) {
            $wl = flow_ikk_waiting_html($t);
            $html .= $wl !== '' ? '<div class="ix-addr">' . $wl . '</div>' : '';
        }
        $preview = flow_inkorg_fast_list_preview($t);
        if ($preview !== '') {
            $html .= '<div class="ix-pre">' . e($preview) . '</div>';
        }
        $manual = function_exists('flow_inkorg_quote_manual_text') ? flow_inkorg_quote_manual_text($t) : '';
        if ($manual !== '') {
            $html .= '<div class="ix-miss">' . e($manual) . '</div>';
        }
        $quoteBadge = function_exists('flow_inkorg_list_quote_status_label') ? flow_inkorg_list_quote_status_label($t) : '';
        if ($quoteBadge !== '') {
            $badgeClass = 'ix-offerstat';
            if (str_starts_with($quoteBadge, 'Utskick misslyckades') || str_starts_with($quoteBadge, 'Låg kvar')) {
                $badgeClass .= ' is-fail';
            } elseif (str_starts_with($quoteBadge, 'I kö')) {
                $badgeClass .= ' is-queued';
            } elseif (str_starts_with($quoteBadge, 'Offert skickad')) {
                $badgeClass .= ' is-sent';
            }
            $html .= '<div class="' . $badgeClass . '">' . e($quoteBadge) . '</div>';
        }
        $html .= '<span class="ix-sr" data-ix-assignee>' . e($assigneeName) . '</span>';
        if (function_exists('flow_inkorg_test_chip_html')) {
            $html .= flow_inkorg_test_chip_html($t, 'ix-sr ix-cat is-test');
        }
        $html .= '</div></a>';
        $html .= '<div class="ix-acts">';
        $html .= '<button type="button" class="ix-act" data-ix-act="read">' . $readLabel . '</button>';
        if ($canClose) {
            $html .= '<button type="button" class="ix-act ix-act-close" data-ix-act="close">Stäng</button>';
        }
        $html .= '</div></li>';
    }
    $html .= '</ul>';
    if ($pages > 1) {
        $html .= '<nav class="chips" aria-label="Sidor">';
        if ($page > 1) {
            $html .= '<a class="chip" href="' . $q(['sida' => $page - 1]) . '">Föregående</a>';
        }
        $html .= '<span class="chip">' . (int) $page . ' / ' . (int) $pages . '</span>';
        if ($page < $pages) {
            $next = $page + 1;
            $html .= '<a class="chip crm-more" data-ix-more="1" data-ix-sida="' . (int) $next . '" href="' . $q(['sida' => $next]) . '" aria-label="Nästa sida">Visa fler</a>';
        }
        $html .= '</nav>';
    }
    // Listans förhämtning gäller bara den här renderingen. Trådvyn och senare
    // läsningar i samma anrop ska se kön som den är just då.
    unset($GLOBALS['_FLOW_LIST_QUOTE_PREFETCH']);

    return $html;
}

function flow_inkorg_fast_range(int $shown, int $total, int $pages, bool $filtered): string
{
    unset($filtered);
    if ($pages > 1 && $total > $shown) {
        return 'visar ' . $shown . ' av ' . $total;
    }

    return (string) $total;
}

/**
 * @param list<array<string, mixed>> $msgs äldst först
 * @param array<string, mixed> $meta
 * @return array<string, mixed>
 */
function flow_inkorg_fast_list_row(string $tid, array $msgs, array $meta): array
{
    $plains = [];
    $newestMsg = null;
    foreach ($msgs as $m) {
        if (!is_array($m)) {
            continue;
        }
        $newestMsg = $m;
        $raw = (string) ($m['body'] ?? $m['body_text'] ?? '');
        $plains[] = mb_substr(trim((string) (preg_replace('/\s+/u', ' ', strip_tags($raw)) ?? '')), 0, 500);
    }
    $row = flow_inkorg_thread_row($tid, $msgs, $meta);
    $row['list_snippet'] = is_array($newestMsg) ? flow_inkorg_list_snippet($newestMsg, 120) : '';
    $hay = $plains;
    foreach ($msgs as $m) {
        if (!is_array($m)) {
            continue;
        }
        $hay[] = (string) ($m['subject'] ?? '');
        $hay[] = (string) ($m['from'] ?? '');
        $hay[] = (string) ($m['from_name'] ?? '');
    }
    $hay[] = (string) ($row['custom_subject'] ?? '');
    $row['search_hay'] = mb_strtolower(implode("\n", $hay));
    $row['list_type'] = (string) ($row['labels']['type'] ?? '');
    $row['list_reminder'] = flow_inkorg_thread_has_reminder($tid);
    $row['list_marks'] = flow_inkorg_list_marks($row);
    $row['message_count'] = count($msgs);
    if (trim((string) ($meta['manual_to'] ?? '')) !== '') {
        $row['manual_to'] = trim((string) $meta['manual_to']); // Nytt ärende: listraden visar kunden, se flow_inkorg_fast_who
    }
    $row['mail_at'] = (string) ($row['last']['received_at'] ?? '');
    if (function_exists('flow_inkorg_stored_offer')) {
        $offer = flow_inkorg_stored_offer($row);
        if ($offer !== '') {
            $row['offer'] = $offer;
            $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
            if (trim((string) ($labels['offer'] ?? '')) === '') {
                $labels['offer'] = $offer;
                $row['labels'] = $labels;
            }
        }
    }
    $linkedId = trim((string) ($meta['contact_id'] ?? $row['contact_id'] ?? ''));
    if ($linkedId !== '' && flow_contacts_inbox_strip_flags_on()) {
        $keys = function_exists('flow_contacts_inbox_customer_keys')
            ? flow_contacts_inbox_customer_keys()
            : ['customer_name', 'customer_email', 'customer_address', 'customer_phone', 'phone', 'customer_city', 'ort', 'postal', 'postnr'];
        foreach (array_merge($keys, ['name', 'email', 'address']) as $key) {
            unset($row[$key]);
        }
        if (is_array($row['lead_customer'] ?? null) && function_exists('flow_inkorg_linked_lead_customer')) {
            $row['lead_customer'] = flow_inkorg_linked_lead_customer($row['lead_customer'], $linkedId);
        }
    } elseif ($linkedId !== '') {
        $keys = function_exists('flow_contacts_inbox_customer_keys')
            ? flow_contacts_inbox_customer_keys()
            : ['customer_name', 'customer_email', 'customer_address', 'customer_phone', 'phone', 'customer_city', 'ort', 'postal', 'postnr'];
        foreach ($keys as $key) {
            if (array_key_exists($key, $meta)) {
                $row[$key] = $meta[$key];
            } else {
                unset($row[$key]);
            }
        }
    } elseif ((string) ($row['customer_email'] ?? '') === '' && function_exists('flow_inkorg_party')) {
        $party = flow_inkorg_party($row);
        $row['customer_email'] = (string) ($party['email'] ?? '');
    }
    if (flow_copy_core() && function_exists('flow_ikk_waiting_on')) {
        $waitingOn = flow_ikk_waiting_on($row);
        if ($waitingOn !== '') { // tenant 1: nyckeln saknas så sparad listrad (JSON-jämförelse) är oförändrad
            $row['_waiting_on'] = $waitingOn;
        }
    }
    unset($row['messages']);
    foreach (['first', 'last'] as $key) {
        if (is_array($row[$key] ?? null)) {
            unset($row[$key]['body'], $row[$key]['body_text'], $row[$key]['headers'], $row[$key]['html'], $row[$key]['attachments']);
        }
    }

    return $row;
}
