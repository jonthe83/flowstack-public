<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/esign_links.php';

/**
 * E-signering: vyerna Lista och Tabell bredvid Tavla, och kontaktväljaren. Samma dokument, filter och ⋮-meny som tavlan
 * (flow_esign_board_groups, flow_esign_menu_html). Bara kunder (flow_esign_links_on); Flow ser tavlan som förut.
 */

const FLOW_ESIGN_VIEWS = ['lista' => 'Lista', 'tabell' => 'Tabell', 'tavla' => 'Tavla'];
const FLOW_ESIGN_ROWS = 50;

function flow_esign_view(): string
{
    $view = is_string($_GET['vy'] ?? null) ? $_GET['vy'] : '';

    return isset(FLOW_ESIGN_VIEWS[$view]) && flow_esign_links_on() ? $view : 'tavla';
}

function flow_esign_view_switch_html(): string
{
    if (!flow_esign_links_on()) {
        return '';
    }
    $html = '<div class="chips esign-scope esign-vy" role="group" aria-label="Vy">';
    foreach (FLOW_ESIGN_VIEWS as $key => $label) {
        $on = flow_esign_view() === $key;
        $html .= '<a class="chip' . ($on ? ' is-on' : '') . '"' . ($on ? ' aria-current="true"' : '') . ' data-esign-vy="' . $key . '" href="' . e(flow_esign_query(['vy' => $key])) . '">' . $label . '</a>';
    }

    return $html . '</div>';
}

/** Kort datum i svensk tid, med år när det inte är i år. Tomt värde ger ett streck. */
function flow_esign_day(?int $ts): string
{
    if ($ts === null) {
        return '–';
    }
    $at = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Stockholm'));
    $months = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];

    return $at->format('j') . ' ' . $months[(int) $at->format('n') - 1] . ($at->format('Y') !== flow_esign_clock()->format('Y') ? ' ' . $at->format('Y') : '');
}

/** Senaste gången någon signatär öppnade dokumentet. @param array<string, mixed> $doc */
function flow_esign_last_opened(array $doc): ?int
{
    $times = [flow_esign_doc_time($doc, ['viewed_at'])];
    foreach ($GLOBALS['_FLOW_ESIGN_SIGNERS'][(string) ($doc['token'] ?? '')] ?? [] as $s) {
        array_push($times, flow_esign_doc_time($s, ['viewed_at']), flow_esign_doc_time($s, ['opened_at']));
    }
    $times = array_filter($times, 'is_int');

    return $times === [] ? null : max($times);
}

/** Väntan som etikett: dagar och vem. Tomt när dokumentet inte väntar på någon. @param array<string, mixed> $doc */
function flow_esign_wait_html(array $doc): string
{
    $wait = flow_esign_waiting($doc);
    if ($wait === null) {
        return '';
    }
    $who = $wait['names'][0] . (count($wait['names']) > 1 ? ' och ' . (count($wait['names']) - 1) . ' till' : '');

    return '<span class="esign-wait' . ($wait['days'] >= FLOW_ESIGN_WAIT_LONG_DAYS ? ' is-long' : '') . '">' . e(flow_esign_wait_text($doc)) . '</span>'
        . ' <span class="esign-wait-who">på ' . e($who) . '</span>';
}

/**
 * Lista eller tabell över samma dokument som tavlans kolumner, nyast först.
 *
 * @param list<array<string, mixed>> $docs
 */
function flow_esign_rows_html(array $docs, string $view): string
{
    if ($docs === []) {
        return '<p class="esign-empty">Inga dokument</p>';
    }
    $time = static fn (array $d): int => flow_esign_doc_time($d, ['signed_at', 'sent_at', 'created_at']) ?? 0;
    usort($docs, static fn (array $a, array $b): int => $time($b) <=> $time($a));
    $limit = max(FLOW_ESIGN_ROWS, min(count($docs), (int) ($_GET['n_rader'] ?? 0))); // taket är kundens egna dokument, som redan är lästa
    $more = count($docs) > $limit;
    $docs = array_slice($docs, 0, $limit);
    flow_esign_page_warm($docs);
    $rows = '';
    foreach ($docs as $doc) {
        $id = flow_esign_public_id($doc);
        $column = flow_esign_list_column(flow_esign_list_status($doc));
        $href = e(flow_esign_query(['kort' => $id]));
        $title = e(flow_esign_card_title($doc));
        $name = e(flow_esign_card_name($doc));
        $email = trim((string) ($doc['epost'] ?? ''));
        $sent = e(flow_esign_day(flow_esign_doc_time($doc, ['sent_at'])));
        $opened = e(flow_esign_day(flow_esign_last_opened($doc)));
        $wait = flow_esign_wait_html($doc);
        $badge = flow_esign_badge_html($doc, $column);
        $menu = flow_esign_menu_html($doc, $column);
        $edit = flow_esign_edit_html($doc, $column);
        $rows .= $view === 'tabell'
            ? '<tr data-esign-rad="' . e($id) . '"><th scope="row"><a href="' . $href . '">' . $title . '</a></th><td>' . $name . ($email !== '' && $email !== flow_esign_card_name($doc) ? '<small>' . e($email) . '</small>' : '') . '</td>'
                . '<td>' . $badge . '</td><td class="esign-num">' . $sent . '</td><td class="esign-num">' . $opened . '</td><td>' . ($wait !== '' ? $wait : '–') . '</td><td class="esign-tbl-menu">' . $menu . '</td></tr>'
                . ($edit !== '' ? '<tr><td colspan="7">' . $edit . '</td></tr>' : '')
            : '<article class="esign-row" data-esign-rad="' . e($id) . '"><a class="esign-row-main" href="' . $href . '"><span class="esign-row-title">' . $title . '</span><span class="esign-row-name">' . $name . '</span>'
                . '<span class="esign-row-dates">Skickat ' . $sent . ' · Senast öppnat ' . $opened . '</span></a>'
                . '<div class="esign-row-state">' . $badge . ($wait !== '' ? '<span>' . $wait . '</span>' : '') . '</div>' . $menu . $edit . '</article>';
    }
    $html = $view === 'tabell'
        ? '<div class="esign-tbl-wrap"><table class="esign-tbl"><thead><tr><th scope="col">Dokument</th><th scope="col">Mottagare</th><th scope="col">Status</th><th scope="col">Skickat</th><th scope="col">Senast öppnat</th><th scope="col">Väntar</th><th scope="col"><span class="sr-only">Åtgärder</span></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
        : '<div class="esign-rows">' . $rows . '</div>';

    return $html . ($more ? '<a class="esign-more" href="' . e(flow_esign_query(['n_rader' => $limit + FLOW_ESIGN_ROWS])) . '">Visa fler</a>' : '');
}

/**
 * Sök i Kontakter. esign.js fyller fälten med data-esign-fill i närmaste data-esign-pick. $name är det dolda fältet med kontaktens id.
 */
function flow_esign_contact_pick_html(string $name, string $contactId = ''): string
{
    if (!flow_esign_links_on()) {
        return '';
    }
    $url = flow_url('index.php?p=fullmakter&intent=kontakt');

    return '<div class="esign-pick"><label class="esign-pick-q">Hämta från Kontakter<input type="search" data-esign-contact-q data-url="' . e($url) . '" autocomplete="off" maxlength="80" placeholder="Sök namn, e-post eller telefon"></label>'
        . '<ul class="esign-hits" data-esign-hits aria-live="polite"></ul><input type="hidden" name="' . e($name) . '" data-esign-fill="id" value="' . e($contactId) . '">'
        . '<span class="esign-pick-on" data-esign-linked' . ($contactId === '' ? ' hidden' : '') . '>Kopplad till Kontakter</span></div>';
}

/** Signatärernas kontaktkort som länkar. @return array<int, string> signatär-id => html */
function flow_esign_signer_contact_links(string $docToken): array
{
    $contacts = array_filter(flow_esign_signer_contacts($docToken), static fn (string $id): bool => flow_esign_contact($id) !== null);

    return array_map(static fn (string $id): string => '· <a href="' . e(flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $id]))) . '">Öppna kontakten</a>', $contacts);
}

/** @param array<string, mixed> $deal */
function flow_esign_deal_href(array $deal): string
{
    return flow_url('index.php?' . http_build_query(['p' => 'affarer', 'f' => 'all', 'open' => (int) $deal['id']]));
}

/** Raden överst i uppladdningen när dokumentet skapas från en affär, med dolt affärs-id. @param array<string, mixed>|null $deal */
function flow_esign_deal_banner_html(?array $deal): string
{
    if ($deal === null) {
        return '';
    }

    return '<p class="esign-from">Avtal för affären <a href="' . e(flow_esign_deal_href($deal)) . '">' . e((string) $deal['name']) . '</a>.'
        . ' Välj en PDF eller starta från en mall. Dokumentet sparas som utkast och inget skickas förrän du själv klickar på Skicka.</p>';
}

/**
 * Kopplat och nästa steg på dokumentets sida. Bara förslag och länkar, inget ändras eller skickas härifrån.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_related_html(array $doc): string
{
    $deal = flow_esign_links_on() ? flow_esign_doc_deal((string) ($doc['token'] ?? '')) : null;
    if ($deal === null) {
        return '';
    }
    $href = e(flow_esign_deal_href($deal));
    $html = '<h2>Affär</h2><p><a href="' . $href . '">' . e((string) $deal['name']) . '</a> · ' . e(flow_deal_step_label((string) $deal['step'], (string) $deal['status'])) . '</p>';
    if (flow_esign_list_status($doc) !== 'signerat') {
        return $html;
    }
    $steps = '';
    if ((string) $deal['status'] !== 'lost' && (string) $deal['step'] !== 'vunnen') {
        $steps .= '<li><a href="' . $href . '">Markera affären som vunnen</a></li>';
    }

    if (flow_app_module_on('bookings')) {
        $steps .= '<li><a href="' . e(flow_url('index.php?p=bookings')) . '">Boka jobbet i kalendern</a></li>';
    }

    return $steps === '' ? $html : $html . '<section class="esign-next" aria-label="Nästa steg"><h2>Avtalet är signerat. Nästa steg:</h2><ul>' . $steps . '</ul></section>';
}
