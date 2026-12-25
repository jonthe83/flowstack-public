<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_search_norm.php';

/*
 * Gemensamt för sökningen i Påminnelser, Ordrar, Kalender och Kontakter:
 * omfång (scope) och snabblistan (intent=quick). Ren logik, ingen SQL.
 */

const FLOW_SEARCH_SCOPES = ['auto', 'mina', 'alla', 'allt'];
const FLOW_SEARCH_QUICK_MAX = 500;
const FLOW_SEARCH_QUICK_DAYS = 30;
/** Färre träffar än så i steg 1 ger steg 2 i auto-läge. */
const FLOW_SEARCH_WIDEN_BELOW = 3;

/** Omfång från GET (?scope=). Okänt eller tomt värde blir auto. */
function flow_search_scope(?string $raw): string
{
    $raw = strtolower(trim((string) $raw));

    return in_array($raw, FLOW_SEARCH_SCOPES, true) ? $raw : 'auto';
}

/**
 * Ska steg 2 (allas öppna + stängda/avklarade/passerade) hämtas?
 * Mina breddar aldrig. Auto breddar bara när steg 1 ger färre än 3 träffar. Alla och Även stängda breddar alltid.
 */
function flow_search_widen(string $scope, int $ownHits): bool
{
    return match ($scope) {
        'alla', 'allt' => true,
        'auto' => $ownHits < FLOW_SEARCH_WIDEN_BELOW,
        default => false,
    };
}

/** Etikett för en träff från ett bredare lager. Lager 1 får ingen etikett (null). */
function flow_search_label(bool $done, bool $annanAnvandare): ?string
{
    if ($done) {
        return 'Avklarad';
    }

    return $annanAnvandare ? 'Annan användare' : null;
}

/**
 * Bygger snabblistan för en modul: bara rader för rätt tenant, med aktivitet senaste 30 dagarna.
 * Rader är ['tenant_id','at' (Y-m-d H:i:s),'id','t','r2','phone','href']. Fler än max ⇒ live false, inga rader.
 *
 * @param list<array<string,mixed>> $rows
 * @return array{v:int,modul:string,etikett:string,genererad:string,live:bool,max:int,rader:list<array<string,string>>}
 */
function flow_search_quick_payload(string $modul, string $etikett, array $rows, int $tenant, int $nowTs, int $max = FLOW_SEARCH_QUICK_MAX): array
{
    $cut = date('Y-m-d H:i:s', $nowTs - FLOW_SEARCH_QUICK_DAYS * 86400);
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || (int) ($r['tenant_id'] ?? -1) !== $tenant) {
            continue;
        }
        $at = (string) ($r['at'] ?? '');
        if ($at === '' || $at < $cut) {
            continue;
        }
        $phone = (string) ($r['phone'] ?? '');
        $bare = preg_replace('/\D+/', '', $phone) ?? '';
        $nat = $bare === '' ? '' : flow_search_norm($phone)['digits'];
        $out[] = [
            'id' => (string) ($r['id'] ?? ''),
            't' => (string) ($r['t'] ?? ''),
            'r2' => (string) ($r['r2'] ?? ''),
            'd' => trim($bare . ' ' . ($nat !== $bare ? $nat : '')),
            'href' => (string) ($r['href'] ?? ''),
        ];
    }
    $live = count($out) <= $max;

    return [
        'v' => 1,
        'modul' => $modul,
        'etikett' => $etikett,
        'genererad' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
        'live' => $live,
        'max' => $max,
        'rader' => $live ? $out : [],
    ];
}

/**
 * <script type="application/json" data-flow-quick="<modul>"> med snabblistan. Rader bygger sidan av data den redan laddat.
 * Taggen är JSON och läses som text av flow-search.js, så HTML-tecken i namn escapas här.
 *
 * @param list<array<string,mixed>> $rows Rader med id, t, r2, phone, href, at (Y-m-d H:i:s)
 */
function flow_search_quick_embed(string $modul, string $etikett, array $rows, int $nowTs): string
{
    // Rader kommer från sidans egen tenant-laddning; taggen stämplas med samma tenant som payloaden filtrerar på.
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 0;
    foreach ($rows as $i => $r) {
        $rows[$i]['tenant_id'] = $tenant;
    }
    $payload = flow_search_quick_payload($modul, $etikett, $rows, $tenant, $nowTs);
    $json = json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

    return '<script type="application/json" data-flow-quick="' . htmlspecialchars($modul, ENT_QUOTES) . '">' . $json . '</script>';
}
