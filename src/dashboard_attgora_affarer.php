<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: Affärer som källa (src affarer, etikett «Affärer»). Bara kundens egna affärer (tenant ur flow_deal_repo, aldrig ur requesten)
 * och bara när flow_deals_enabled(). Öppna affärer där den inloggade är ansvarig (deals.assignee = Mina-namnet) eller som saknar ansvarig (oägda).
 * Bolagsfilter som i Affärer (flow_record_company_allowed). Tak 10 rader + «Visa alla i Affärer». Läser bara, skriver inget, skickar inget.
 *
 * Nästa steg: affärer har inget fält för det än (punkt 6). dashboard_attgora_affar_next() ger null, och då gäller «saknar nästa steg» (Idag).
 * Punkt 6 fyller den funktionen med ['day' => 'Y-m-d', 'text' => '...']; gruppregeln är redan klar: före idag = Försenat, idag = Idag, senare = Kommande.
 */

const DASHBOARD_ATTGORA_AFFARER_LIMIT = 10;

/** Källan är på när Affärer är på för kunden (flow_deals_enabled: kund, Påminnelser på, ej begränsad roll). Styr också fliken. */
function dashboard_attgora_affarer_on(): bool
{
    require_once __DIR__ . '/deals/domain.php';

    return flow_deals_enabled();
}

/**
 * Affärens nästa steg: ['day' => 'Y-m-d', 'text' => string] eller null (saknar nästa steg → visas som "Bestäm nästa steg" under Idag).
 *
 * @param array<string,mixed> $deal
 * @return array{day:string,text:string}|null
 */
function dashboard_attgora_affar_next(array $deal): ?array
{
    $text = trim((string) ($deal['next_step_text'] ?? ''));
    if ($text === '') {
        return null;
    }
    $date = trim((string) ($deal['next_step_date'] ?? ''));

    return ['day' => $date !== '' ? $date : date('Y-m-d'), 'text' => $text];
}

/**
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_affarer(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => flow_url('index.php?p=affarer')];
    $pdo = $ctx['pdo'] ?? null;
    $me = trim((string) ($ctx['me_name'] ?? ''));
    if (!$pdo instanceof PDO || $me === '' || !dashboard_attgora_affarer_on()) { // fail-closed utan känt namn
        return $out;
    }
    $now = $ctx['now'];
    $today = $now->format('Y-m-d');
    $mine = [];
    foreach (flow_deal_repo($pdo)->listFor('open', null, '', []) as $d) { // tenant-scopad SQL
        $who = trim((string) ($d['assignee'] ?? ''));
        if (($who !== '' && $who !== $me) || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($d['company'] ?? null))) {
            continue;
        }
        $mine[] = $d;
    }
    $out['more'] = count($mine) > DASHBOARD_ATTGORA_AFFARER_LIMIT;
    $mine = array_slice($mine, 0, DASHBOARD_ATTGORA_AFFARER_LIMIT);
    $labels = flow_deal_contact_labels($pdo, array_map(static fn (array $d): string => (string) ($d['contact_id'] ?? ''), $mine));
    foreach ($mine as $d) {
        $id = (int) ($d['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $next = dashboard_attgora_affar_next($d);
        $day = $next !== null ? $next['day'] : $today;
        $cid = trim((string) ($d['contact_id'] ?? ''));
        $out['items'][] = [
            'key' => 'affarer:' . $id,
            'kund' => trim((string) ($labels[$cid] ?? '')),
            'src' => 'affarer',
            'src_label' => 'Affärer',
            'group' => $day < $today ? 'late' : ($day === $today ? 'today' : 'upcoming'),
            'title' => $next !== null ? $next['text'] : 'Bestäm nästa steg',
            'sub' => implode(' · ', array_filter([$labels[$cid] ?? '', trim((string) ($d['name'] ?? '')), $next !== null ? '' : 'affären saknar nästa steg'], static fn (string $s): bool => $s !== '')),
            'meta' => trim((string) ($d['assignee'] ?? '')) === '' ? 'Ingen ansvarig' : '', // oägd affär: märks på raden (visas som meta i lines_html)
            'when' => $day > $today ? dashboard_attgora_day_label($day) : ($day === $today ? 'idag' : dashboard_attgora_when($day . ' 00:00:00', $now, false)),
            'at' => $day . ' 00:00:00',
            'day' => $day,
            'contact_id' => $cid,
            'actions' => [['kind' => 'link', 'href' => flow_url('index.php?' . http_build_query(['p' => 'affarer', 'open' => $id])), 'label' => 'Öppna affären']],
        ];
    }

    return $out;
}
