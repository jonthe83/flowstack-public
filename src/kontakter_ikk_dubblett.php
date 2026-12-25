<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * IKK C3: «N kontakter ser ut som dubbletter» i kontaktlistan, bara kärnkund (flow_copy_core(), tenant ≠ 1).
 * Granska visar paren ur flow_kontakt_dedupe_plan() (uncertain, needs_review och merges, samma e-post eller samma adress, #1722).
 * En grupp med tre eller fler i merges ger par mot vinnaren, inte alla par. Avfärda sparar ett fingeravtryck av paret
 * i contact_dedupe_dismissed; ändras namn, e-post, telefon eller adress i någon av kontakterna får paret ett nytt
 * fingeravtryck och visas igen. Ingen sammanslagning, ingen radering, inga utskick.
 */

/** shortcut: planen skannar bara de senast ändrade kontakterna, inte hela registret; höj eller flytta till ett jobb om äldre dubbletter ska hittas. */
const FLOW_IKK_DEDUPE_SCAN = 500;

/** @param array<string, mixed> $row @return list<string> namn, e-post, telefon (bara siffror/+), adress */
function flow_ikk_dedupe_norm(array $row): array
{
    $addr = trim((string) ($row['street'] ?? '') . ' ' . (string) ($row['postal_code'] ?? '') . ' ' . (string) ($row['city'] ?? ''));

    return [
        flow_kontakt_fold_text(flow_kontakt_row_name($row)),
        strtolower(flow_kontakt_row_email($row)),
        preg_replace('/[^\d+]/', '', flow_kontakt_row_phone($row)) ?? '',
        flow_kontakt_fold_text($addr),
    ];
}

/** Fingeravtryck av paret: tenant, sorterade id och varje kontakts normaliserade namn, e-post, telefon och adress. */
function flow_ikk_dedupe_fingerprint(array $a, array $b): string
{
    $pair = [(string) ($a['id'] ?? '') => $a, (string) ($b['id'] ?? '') => $b];
    ksort($pair, SORT_STRING);
    $parts = [(string) flow_tenant_param(), implode(',', array_keys($pair))];
    foreach ($pair as $row) {
        $parts[] = implode("\x1f", flow_ikk_dedupe_norm($row));
    }

    return hash('sha256', implode('|', $parts));
}

/** @return array<string, array<string, mixed>> senast ändrade kontakter (id => rad), tenantbegränsat av repot */
function flow_ikk_dedupe_recent(PDO $pdo): array
{
    $out = [];
    $rows = flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], '', [], 'ORDER BY updated_at DESC LIMIT ' . FLOW_IKK_DEDUPE_SCAN);
    foreach ($rows as $db) {
        $data = json_decode((string) ($db['row_json'] ?? ''), true);
        if (is_array($data)) {
            $data['id'] = (string) ($db['id'] ?? '');
            $out[$data['id']] = $data;
        }
    }

    return $out;
}

/**
 * Öppna förslag för aktuell tenant: [{a, b, fp}]. Tom för flow (tenant 1) och när något saknas. Räknas om vid varje anrop; sidan anropar en gång.
 *
 * @return list<array{a: array<string, mixed>, b: array<string, mixed>, fp: string}>
 */
function flow_ikk_dedupe_pairs(): array
{
    if (!flow_copy_core() || !function_exists('flow_contact_store_pdo')) {
        return [];
    }
    $tenant = flow_tenant_param();
    try {
        $pdo = flow_contact_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $rows = flow_ikk_dedupe_recent($pdo);
        $guard = flow_kontakt_merge_skip_guard(true); // planen får inte logga «hoppades över» på en sidvisning
        $plan = flow_kontakt_dedupe_plan($rows, null);
        unset($guard);
        $cands = [];
        // «merges» (samma e-post eller adress, inget hinder) är också möjliga dubbletter: varningen vid sparande hittar dem, så listan måste göra det.
        $mergePairs = array_map(static fn (array $m): array => ['ids' => [(string) $m['from'], (string) $m['to']]], $plan['merges']);
        foreach (array_merge($plan['uncertain'], $plan['needs_review'], $mergePairs) as $item) {
            $ids = $item['ids'];
            // Grupper med fler än två (personal/plattform-adress) är inga par att granska här.
            if (count($ids) === 2 && isset($rows[$ids[0]], $rows[$ids[1]])) {
                $fp = flow_ikk_dedupe_fingerprint($rows[$ids[0]], $rows[$ids[1]]);
                $cands[$fp] = ['a' => $rows[$ids[0]], 'b' => $rows[$ids[1]], 'fp' => $fp];
            }
        }
        if ($cands === []) {
            return [];
        }
        $st = $pdo->prepare('SELECT fingerprint FROM contact_dedupe_dismissed WHERE tenant_id = ?');
        $st->execute([$tenant]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $fp) {
            unset($cands[(string) $fp]);
        }
        return array_values($cands);
    } catch (Throwable $e) {
        static $logged = false; // sidan ritas utan ruta; bara klassen loggas (meddelandet kan bära SQL), högst en gång per request
        if (!$logged) {
            $logged = true;
            error_log('kontakter dubbletter: ' . get_class($e));
        }

        return [];
    }
}

const FLOW_IKK_DEDUPE_CACHE_TTL = 300;

/** Filcache i temp-katalogen: GET-sidor släpper sessionen före rendering, så sessionen duger inte. Nyckel per datamapp och tenant. */
function flow_ikk_dedupe_cache_file(): string
{
    $salt = (function_exists('flow_data_dir') ? flow_data_dir() : 'flow') . '.t' . flow_tenant_param();

    return rtrim(sys_get_temp_dir(), '/') . '/flow-ikk-dedupe-' . substr(hash('sha256', $salt), 0, 16);
}

/**
 * Antal öppna förslag till rutan i listan, ur filcachen (5 min; bara tidpunkt och antal, inga id eller kunddata).
 * Granska räknar alltid färskt och färskar cachen. Avfärda tömmer den. Utan skrivbar temp-katalog räknas det som förut.
 * shortcut: en ändrad kontakt syns i rutans antal först efter TTL, eller direkt i Granska.
 */
function flow_ikk_dedupe_count(): int
{
    $file = flow_ikk_dedupe_cache_file();
    $raw = !is_link($file) && is_file($file) ? @file_get_contents($file) : false;
    $hit = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($hit) && is_int($hit['at'] ?? null) && is_int($hit['n'] ?? null) && $hit['n'] >= 0 && time() - $hit['at'] < FLOW_IKK_DEDUPE_CACHE_TTL) {
        return $hit['n'];
    }

    return count(flow_ikk_dedupe_pairs_cached());
}

/** Färskt beräknade förslag (som flow_ikk_dedupe_pairs); skriver cachen.
 *
 * @return list<array{a: array<string, mixed>, b: array<string, mixed>, fp: string}>
 */
function flow_ikk_dedupe_pairs_cached(): array
{
    $pairs = flow_ikk_dedupe_pairs();
    $json = json_encode(['at' => time(), 'n' => count($pairs)]);
    $file = flow_ikk_dedupe_cache_file();
    // Unik temp-fil + rename: skriver aldrig genom en symlänk och ingen läsare ser en halv fil. Fel: tyst.
    $tmp = @tempnam(dirname($file), 'flow-ikk-');
    if ($tmp !== false) {
        if (@chmod($tmp, 0600) && @file_put_contents($tmp, $json) !== false && @rename($tmp, $file)) {
            return $pairs;
        }
        @unlink($tmp);
    }

    return $pairs;
}

/** Åtgärden kontakter.dedupe_avfarda. Tenant ur sessionen, aldrig ur indata; fingeravtrycket räknas om ur kontakterna, aldrig ur indata. */
function flow_ikk_dedupe_dismiss(array $post): string
{
    if (!flow_copy_core()) {
        throw new InvalidArgumentException('Okänd åtgärd.');
    }
    $a = trim((string) ($post['a'] ?? ''));
    $b = trim((string) ($post['b'] ?? ''));
    $pdo = flow_contact_store_pdo();
    if ($a === '' || $b === '' || $a === $b || !$pdo instanceof PDO) {
        throw new InvalidArgumentException('Ogiltigt förslag.');
    }
    $found = [];
    foreach (flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], 'id IN (?, ?)', [$a, $b]) as $db) {
        $row = json_decode((string) ($db['row_json'] ?? ''), true);
        if (is_array($row)) {
            $found[(string) $db['id']] = ['id' => (string) $db['id']] + $row;
        }
    }
    if (count($found) !== 2) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $ids = array_keys($found);
    sort($ids, SORT_STRING);
    $sql = ($driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
        . ' INTO contact_dedupe_dismissed (tenant_id, fingerprint, ids_key, dismissed_by, created_at) VALUES (?, ?, ?, ?, ?)';
    try {
        if (flow_schema_ddl_allowed()) {
            flow_ensure_contact_dedupe_dismissed_table($pdo, $driver);
        }
        $pdo->prepare($sql)->execute([
            flow_tenant_param(),
            flow_ikk_dedupe_fingerprint($found[$a], $found[$b]),
            mb_substr(implode(',', $ids), 0, 191),
            mb_substr((string) (function_exists('flow_auth_user_email') ? flow_auth_user_email() : ''), 0, 191),
            date('Y-m-d H:i:s'),
        ]);
    } catch (PDOException) {
        // InvalidArgumentException, inte RuntimeException: bara den visar texten (422) i flow_public_error_text; RuntimeException blir 500 «Något gick fel.»
        throw new InvalidArgumentException('Kunde inte spara avfärdandet.');
    }
    @unlink(flow_ikk_dedupe_cache_file());

    return '';
}

/** Ruta överst i listan: antal, «Granska» och, med ?dubbletter=1, paren med «Avfärda». Tom sträng för flow och när inget finns. */
function flow_ikk_dedupe_html(bool $review): string
{
    $pairs = $review ? flow_ikk_dedupe_pairs_cached() : [];
    $n = $review ? count($pairs) : flow_ikk_dedupe_count();
    if ($n === 0) {
        return $review ? '<div class="kt-dedupe" data-kt-dedupe><p>Inga dubbletter att granska.</p></div>' : '';
    }
    $list = flow_url('index.php?p=kontakter');
    $html = '<div class="kt-dedupe" data-kt-dedupe><p>' . e($n === 1 ? '1 kontakt ser ut som en dubblett' : $n . ' kontakter ser ut som dubbletter')
        . ' <a class="chip" href="' . e($review ? $list : $list . '&dubbletter=1') . '">' . ($review ? 'Dölj' : 'Granska') . '</a></p>';
    if ($review) {
        $html .= '<ul class="kt-dedupe-list">';
        foreach ($pairs as $pair) {
            $html .= '<li><form method="post" action="' . e($list) . '">' . flow_csrf_field()
                . '<input type="hidden" name="action" value="kontakter.dedupe_avfarda">'
                . '<input type="hidden" name="a" value="' . e((string) $pair['a']['id']) . '">'
                . '<input type="hidden" name="b" value="' . e((string) $pair['b']['id']) . '">';
            foreach ([$pair['a'], $pair['b']] as $row) {
                $html .= '<span class="kt-dedupe-c"><a href="' . e($list . '&id=' . rawurlencode((string) $row['id'])) . '">'
                    . e(flow_kontakt_row_name($row) ?: (string) ($row['street'] ?? '') ?: (string) $row['id']) . '</a> '
                    . e(flow_kontakt_row_email($row)) . ' ' . e(flow_kontakt_row_phone($row)) . '</span> ';
            }
            $html .= '<button type="submit" class="chip">Avfärda</button></form></li>';
        }
        $html .= '</ul>';
    }

    return $html . '</div>';
}
