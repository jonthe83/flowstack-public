<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Steg 1 i visionsplanen: samlad vy över alla kopplade mejlkonton.
 * Kontomärke per tråd och filterchips i vyraden.
 */

/** Kundens synliga mejlkonton, cachade per request. Tomt för flow (tenant 1). */
function flow_inbox_accounts_for_tenant(): array
{
    static $cache = [];
    $tid = function_exists('flow_tenant_id') ? (int) flow_tenant_id() : 0;
    if (isset($cache[$tid])) {
        return $cache[$tid];
    }
    $cache[$tid] = [];
    if ($tid < 2 || !class_exists('FlowMailAccountsRepository')) {
        return [];
    }
    try {
        $pdo = function_exists('flow_store') ? flow_store() : null;
        if ($pdo instanceof FlowPdoStore) {
            $pdo = $pdo->pdo();
        }
        if (!$pdo instanceof PDO) {
            return [];
        }
        $repo = new FlowMailAccountsRepository($pdo);
        $rows = $repo->listForTenant($tid);
        $out = [];
        foreach ($rows as $r) {
            if ((int) ($r['feat_mail'] ?? 0) === 0) {
                continue;
            }
            $out[] = [
                'id' => (string) $r['id'],
                'address' => strtolower(trim((string) $r['address'])),
                'provider' => (string) $r['provider'],
            ];
        }
        $cache[$tid] = $out;

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/** Mejlkontots adress som tog emot tråden (lowercase). Tom om okänt. */
function flow_inbox_thread_account(array $t): string
{
    $accounts = flow_inbox_accounts_for_tenant();
    if ($accounts === []) {
        return '';
    }
    $index = [];
    foreach ($accounts as $a) {
        $index[$a['address']] = true;
    }
    // graph_mailbox on messages
    foreach ([($t['last'] ?? []), ($t['first'] ?? [])] as $m) {
        if (!is_array($m)) {
            continue;
        }
        $gm = strtolower(trim((string) ($m['graph_mailbox'] ?? '')));
        if ($gm !== '' && isset($index[$gm])) {
            return $gm;
        }
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $gm = strtolower(trim((string) ($m['graph_mailbox'] ?? '')));
        if ($gm !== '' && isset($index[$gm])) {
            return $gm;
        }
    }
    // Fallback: check 'to' header for a known account address
    foreach ([($t['first'] ?? []), ($t['last'] ?? [])] as $m) {
        if (!is_array($m)) {
            continue;
        }
        $to = strtolower((string) ($m['to'] ?? ''));
        foreach ($index as $addr => $_) {
            if (str_contains($to, $addr)) {
                return $addr;
            }
        }
    }

    return '';
}

/** True om tråden matchar kontofiltret. Tomt filter = alla. */
function flow_inbox_thread_matches_account(array $t, string $accountFilter): bool
{
    if ($accountFilter === '') {
        return true;
    }
    $filter = strtolower(trim($accountFilter));
    $detected = flow_inbox_thread_account($t);
    if ($detected !== '') {
        return $detected === $filter;
    }
    // Fallback: direct graph_mailbox check when no accounts configured
    foreach ([($t['first'] ?? []), ($t['last'] ?? [])] as $m) {
        if (is_array($m)) {
            $gm = strtolower(trim((string) ($m['graph_mailbox'] ?? '')));
            if ($gm !== '' && $gm === $filter) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Filterchips i vyraden: «Alla konton» + ett per konto.
 * Tom sträng om ≤1 konto (inget filter behövs).
 *
 * @param string $current Aktivt kontofilter (GET-param konto)
 * @param string $box     Valt bolag
 */
function flow_inbox_account_filter_html(string $current, string $box): string
{
    $accounts = flow_inbox_accounts_for_tenant();
    if (count($accounts) < 2) {
        return '';
    }
    $current = strtolower(trim($current));
    $href = static function (string $konto) use ($box): string {
        $base = function_exists('flow_inkorg_design_keep') ? flow_inkorg_design_keep($box) : null;
        if (!is_array($base)) {
            $base = ['p' => 'inkorg', 'box' => $box];
        }
        if ($konto !== '') {
            $base['konto'] = $konto;
        } else {
            unset($base['konto']);
        }
        $base = array_filter($base, static fn($v) => $v !== '' && $v !== null);

        return function_exists('flow_url') ? flow_url('index.php?' . http_build_query($base)) : 'index.php?' . http_build_query($base);
    };
    $esc = static fn(string $v): string => function_exists('e') ? e($v) : htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    $html = '<div class="ix-nd-accounts" aria-label="Filtrera per konto">';
    $allOn = $current === '';
    $html .= '<a class="ix-nd-chip' . ($allOn ? ' is-on' : '') . '" href="' . $esc($href('')) . '">Alla konton</a>';
    foreach ($accounts as $a) {
        $on = $current === $a['address'];
        $label = $a['address'];
        $html .= '<a class="ix-nd-chip' . ($on ? ' is-on' : '') . '" href="' . $esc($href($a['address'])) . '" title="' . $esc($label) . '">' . $esc(flow_inbox_account_short($label)) . '</a>';
    }
    $html .= '</div>';

    return $html;
}

/** Kort visningsnamn: local-part@domain → local-part@dom... om >28 tecken. */
function flow_inbox_account_short(string $addr): string
{
    if (mb_strlen($addr) <= 28) {
        return $addr;
    }
    $at = strpos($addr, '@');
    if ($at === false) {
        return mb_substr($addr, 0, 25) . '…';
    }
    $local = substr($addr, 0, $at);
    $domain = substr($addr, $at + 1);
    $maxDom = max(4, 25 - strlen($local));

    return $local . '@' . (strlen($domain) > $maxDom ? substr($domain, 0, $maxDom - 1) . '…' : $domain);
}
