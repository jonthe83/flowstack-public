<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skräppostmappen (junkemail) via Graph-delta, för varje brevlåda som pollas. Ingen inställning: på för alla kunder.
 * Egen markör i graph_state['junk'][<bolag>]; inkorgens nycklar (delta, delta_*) läses och skrivs aldrig här, och ett fel stannar här.
 * Ingen webhook: skräppost är inte bråttom, var femte minut räcker.
 */

/** Första hämtningen: så långt bak i tiden, och högst så många sidor (25 mejl per sida, nyast först). */
const FLOW_JUNK_BACKFILL_DAYS = 14;
const FLOW_JUNK_BACKFILL_PAGES = 8;
const FLOW_JUNK_PAGE_SIZE = 25;
const FLOW_JUNK_INTERVAL_SEC = 300;

/**
 * Tar in en sidas mejl. $s är brevlådans läge: done (klara id på sidan), fail_id och fails. Falskt när sidan ska tas om.
 * Ett mejl som aldrig går att ta in släpps efter fem försök: skräppost får inte stå still på ett trasigt mejl.
 *
 * @param array<string, mixed> $s
 * @param list<string> $ids
 * @param callable(string): array<string, mixed> $ingest
 * @param callable(): bool $timeUp
 */
function flow_junk_page(array &$s, array $ids, callable $ingest, callable $timeUp): bool
{
    $done = array_map('strval', (array) ($s['done'] ?? []));
    $n = 0;
    foreach ($ids as $id) {
        if (in_array($id, $done, true)) {
            continue;
        }
        if ($timeUp()) {
            $s['done'] = $done;

            return false;
        }
        $n++;
        try {
            $ok = !empty($ingest($id)['ok']);
        } catch (Throwable $e) {
            $ok = false;
            flow_inkorg_junk_log('intag ' . $e::class);
        }
        if (!$ok) {
            $s['fails'] = ($s['fail_id'] ?? '') === $id ? (int) ($s['fails'] ?? 0) + 1 : 1;
            $s['fail_id'] = $id;
            if ($s['fails'] < 5) {
                $s['done'] = $done;
                $s['next_at'] = time() + FLOW_JUNK_INTERVAL_SEC;

                return false;
            }
            flow_inkorg_junk_log('ett mejl hoppades över efter fem försök');
        }
        $done[] = $id;
        $s['seen'] = (int) ($s['seen'] ?? 0) + 1;
    }
    unset($s['fail_id'], $s['fails'], $s['done']);

    return true;
}

/** Sista steget i mejlsynken. Kastar aldrig. @return array<string, array<string, mixed>> per bolag */
function flow_graph_junk_sync(int $maxPages = 2): array
{
    $out = [];
    try {
        if (!flow_graph_configured()) {
            return [];
        }
        $boxes = flow_graph_poll_mailboxes();
        $floors = flow_m365_account_boxes(null, true);
        $all = (array) (flow_graph_state()['junk'] ?? []);
        if (array_diff_key($all, $boxes) !== []) {
            flow_graph_state_update(static function (array &$d) use ($boxes): bool {
                $d['junk'] = array_intersect_key((array) ($d['junk'] ?? []), $boxes);

                return true;
            });
        }
        foreach ($boxes as $co => $box) {
            if (flow_graph_tick_time_up()) {
                break;
            }
            $s = is_array($all[$co] ?? null) ? $all[$co] : [];
            if ((int) ($s['next_at'] ?? 0) > time()) {
                continue;
            }
            $before = $s;
            try {
                $s = flow_graph_junk_box((string) $co, (string) $box, $s, (int) ($floors[$co]['floor'] ?? 0), $maxPages);
            } catch (Throwable $e) {
                $s = $before;
                $s['next_at'] = time() + FLOW_JUNK_INTERVAL_SEC;
                flow_inkorg_junk_log('synk ' . $e::class);
            }
            $out[$co] = ['seen' => (int) ($s['seen'] ?? 0), 'error' => (string) ($s['error'] ?? '')];
            unset($s['seen']);
            flow_graph_state_update(static function (array &$d) use ($co, $s): bool {
                $d['junk'][$co] = $s;

                return true;
            });
        }
    } catch (Throwable $e) {
        flow_inkorg_junk_log('synk ' . $e::class);
    }

    return $out;
}

/**
 * Högst $maxPages sidor för en brevlåda. Läget sparas av anroparen.
 *
 * @param array<string, mixed> $s
 * @return array<string, mixed>
 */
function flow_graph_junk_box(string $co, string $box, array $s, int $floor, int $maxPages): array
{
    $link = static fn (int $since): string => 'users/' . rawurlencode($box)
        . "/mailFolders('junkemail')/messages/delta?\$select=id,receivedDateTime&\$filter=receivedDateTime+ge+" . gmdate('Y-m-d\TH:i:s\Z', $since)
        . '&$orderby=receivedDateTime+desc';
    unset($s['error'], $s['next_at']);
    if ((string) ($s['link'] ?? '') === '') {
        // Första gången 14 dagar bakåt, efter en utgången markör från senaste lyckade läsningen. Aldrig före kontots connected_at.
        $ok = (int) ($s['ok_at'] ?? 0);
        $s = ['link' => $link(max($floor, $ok - 600, time() - FLOW_JUNK_BACKFILL_DAYS * 86400)), 'started' => time(), 'pages' => 0, 'ok_at' => $ok];
    }
    for ($p = 0; $p < $maxPages; $p++) {
        if (flow_graph_tick_time_up()) {
            break;
        }
        $r = flow_graph_api('GET', (string) $s['link'], null, ['Prefer: odata.maxpagesize=' . FLOW_JUNK_PAGE_SIZE]);
        $code = (int) ($r['code'] ?? 0);
        if ($code !== 200) {
            $s['error'] = 'http ' . $code;
            $s['next_at'] = time() + FLOW_JUNK_INTERVAL_SEC;
            if ($code === 410 || $code === 400) {
                $s['link'] = '';
                unset($s['done']);
            }
            flow_inkorg_junk_log('delta ' . $s['error']);
            break;
        }
        $ids = [];
        foreach ((array) ($r['body']['value'] ?? []) as $m) {
            if (is_array($m) && !isset($m['@removed']) && (string) ($m['id'] ?? '') !== '') {
                $ids[] = (string) $m['id'];
            }
        }
        if (!flow_junk_page($s, $ids, static fn (string $id): array => flow_graph_ingest_once($co, $id, false, true, true), 'flow_graph_tick_time_up')) {
            break;
        }
        $delta = (string) ($r['body']['@odata.deltaLink'] ?? '');
        if ($delta !== '') {
            $s = ['link' => $delta, 'ok_at' => time(), 'next_at' => time() + FLOW_JUNK_INTERVAL_SEC, 'seen' => (int) ($s['seen'] ?? 0)];
            break;
        }
        $s['link'] = (string) ($r['body']['@odata.nextLink'] ?? '');
        $s['pages'] = (int) ($s['pages'] ?? 0) + 1;
        if (isset($s['started']) && $s['pages'] >= FLOW_JUNK_BACKFILL_PAGES) {
            // Sidtaket: äldre skräppost lämnas i Outlook. Markören börjar om vid starttiden så inget nytt missas.
            $s['link'] = $link((int) $s['started'] - 60);
            unset($s['started']);
        }
    }

    return $s;
}
