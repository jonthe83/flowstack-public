<?php

declare(strict_types=1);

/** Är Microsoft 365 kopplat för en kund (tenant ≥ 2)? Flow (tenant 1) är alltid falsk: flow behåller sina texter. Cache per request och tenant. */
function flow_ikk_m365_on(): bool
{
    static $c = [];
    $k = function_exists('flow_tenant_id') ? (int) flow_tenant_id() : 0;
    return $c[$k] ??= flow_copy_core() && function_exists('flow_graph_configured') && flow_graph_configured();
}

/** Har kunden bransch-produkter (batteri, sol, laddbox, service)? Bara kärnkund; flow styr själv. */
function flow_ikk_bransch_on(): bool
{
    if (!flow_copy_core()) {
        return false;
    }
    return array_intersect(['batteri', 'sol', 'laddbox', 'service'], array_map('strval', array_keys((array) flow_job_types()))) !== [];
}

/**
 * Kontoetikett för ett ärende (bara kund, tenant ≥ 2; flow får tom sträng).
 * Fler än ett konto: visar kontots adress (trunkerad). Ett konto: «Microsoft 365» eller «Vidarebefordrat».
 */
function flow_ikk_account_label(array $t): string
{
    if (!flow_copy_core()) {
        return '';
    }
    // Vision steg 1: visa kontots adress när kunden har fler än ett konto
    if (function_exists('flow_inbox_accounts_for_tenant') && count(flow_inbox_accounts_for_tenant()) > 1) {
        $addr = function_exists('flow_inbox_thread_account') ? flow_inbox_thread_account($t) : '';
        if ($addr !== '') {
            return function_exists('flow_inbox_account_short') ? flow_inbox_account_short($addr) : $addr;
        }
    }
    $ses = false;
    foreach (array_merge([$t, (array) ($t['first'] ?? []), (array) ($t['last'] ?? [])], array_values((array) ($t['messages'] ?? []))) as $m) {
        if (!is_array($m)) {
            continue;
        }
        if ((string) ($m['graph_mailbox'] ?? '') !== '') {
            return flow_ikk_m365_on() ? 'Microsoft 365' : '';
        }
        $ses = $ses || ($m['source'] ?? '') === 'ses';
    }
    return $ses ? 'Vidarebefordrat' : '';
}

/** Liten etikett (HTML) för listrad och trådhuvud. */
function flow_ikk_account_chip_html(array $t): string
{
    $l = flow_ikk_account_label($t);
    return $l === '' ? '' : '<span class="ix-acct">' . e($l) . '</span>';
}

/** Finns ett svarsutkast som väntar på granskning i ärendet? (Samma utkastrader som tråden visar: kind reply, state pending.) */
function flow_ikk_has_reply_draft(array $open): bool
{
    foreach ((array) ($open['drafts'] ?? []) as $d) {
        if (is_array($d) && ($d['kind'] ?? '') === 'reply' && ($d['state'] ?? '') === 'pending') {
            return true;
        }
    }
    return false;
}

/** Text ovanför svarsrutan när ett utkast finns. Inget får förutsätta M365. */
function flow_ikk_draft_note(): string
{
    return flow_ikk_m365_on()
        ? 'Svarsutkastet ligger i dina Outlook-utkast. Flowstack skickar aldrig åt dig.'
        : 'Svarsutkastet ligger i Flowstack. Flowstack skickar aldrig åt dig.';
}

/** Namn och adress ur «Namn <adress>»; tomma när ingen adress finns. */
function flow_ikk_party(string $raw): array
{
    $raw = trim($raw);
    if (preg_match('/^(.*?)<([^>]+)>$/', $raw, $m) === 1) {
        $name = trim($m[1], " \t\"'");
        $addr = mb_strtolower(trim($m[2]));
    } else {
        $name = '';
        $addr = mb_strtolower($raw);
    }
    return str_contains($addr, '@') ? [$name !== '' ? $name : $addr, $addr] : ['', ''];
}

/**
 * «Väntar på <namn eller adress>»: senaste externa mottagare av vårt senaste utgående meddelande (utanför våra egna adresser/domäner),
 * annars kontakten på ärendet (senaste externa avsändare). Bara headerfält som redan lagras, ingen läsning av mejltext. Tom när data saknas.
 */
function flow_ikk_waiting_on(array $t): string
{
    if (!flow_copy_core()) {
        return '';
    }
    if (isset($t['_waiting_on'])) { // listrader har inga messages: värdet räknas ut före unset i list_row
        return (string) $t['_waiting_on'];
    }
    $msgs = array_values(array_filter((array) ($t['messages'] ?? []), 'is_array'));
    usort($msgs, static fn (array $a, array $b): int => strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? '')));
    $isOut = static fn (array $m): bool => function_exists('flow_auto_message_is_outgoing') && flow_auto_message_is_outgoing($m);
    $ownDom = [];
    $free = ['gmail.com', 'googlemail.com', 'outlook.com', 'outlook.se', 'hotmail.com', 'hotmail.se', 'live.com', 'live.se', 'msn.com', 'icloud.com', 'me.com', 'yahoo.com', 'yahoo.se', 'telia.com', 'bredband.net', 'proton.me', 'protonmail.com'];
    $own = static function (string $addr) use (&$ownDom): bool {
        $dom = strtolower((string) substr(strrchr($addr, '@') ?: '', 1));
        return in_array($dom, $ownDom, true) || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($addr));
    };
    foreach ($msgs as $m) {
        if ($isOut($m) && ($f = flow_ikk_party((string) ($m['from'] ?? '')))[1] !== '') {
            $d = strtolower((string) substr(strrchr($f[1], '@') ?: '', 1));
            if (!in_array($d, $free, true)) { // fria e-postdomäner är aldrig «egna»
                $ownDom[] = $d;
            }
        }
    }
    for ($i = count($msgs) - 1; $i >= 0; $i--) {
        if (!$isOut($msgs[$i])) {
            continue;
        }
        $to = array_reverse(preg_split('/[;,](?=(?:[^"]*"[^"]*")*[^"]*$)/', (string) ($msgs[$i]['to'] ?? '')) ?: []);
        foreach ($to as $raw) {
            [$name, $addr] = flow_ikk_party((string) $raw);
            if ($addr !== '' && !$own($addr)) {
                return 'Väntar på ' . $name;
            }
        }
        break; // bara det senaste utgående meddelandet
    }
    for ($i = count($msgs) - 1; $i >= 0; $i--) {
        if ($isOut($msgs[$i])) {
            continue;
        }
        [$name, $addr] = flow_ikk_party((string) ($msgs[$i]['from'] ?? ''));
        if ($addr !== '' && !$own($addr)) {
            return 'Väntar på ' . $name;
        }
    }
    return '';
}

/** Liten rad «Väntar på …» för Väntar-köns rader och trådhuvud (bara parkerade ärenden hos kund). */
function flow_ikk_waiting_html(array $t): string
{
    if (!flow_copy_core() || !function_exists('flow_inkorg_status_face') || flow_inkorg_status_face((string) ($t['status'] ?? '')) !== 'parked') {
        return '';
    }
    $w = flow_ikk_waiting_on($t);
    return $w === '' ? '' : '<span class="ix-waiting">' . e($w) . '</span>';
}

/**
 * Är Microsoft 365 kopplat sett från Kalendern? Kalendersidan laddar inte inkorg_graph.php vid start (calendar_wave_gate_test),
 * så filen läses in först här och bara för kärnkunder (flow, tenant 1, kortsluts före och laddar den aldrig).
 */
function flow_ikk_calendar_m365_on(): bool
{
    if (!flow_copy_core()) {
        return false;
    }
    if (!function_exists('flow_graph_configured')) {
        require_once __DIR__ . '/inkorg_graph.php';
    }
    return flow_ikk_m365_on();
}
