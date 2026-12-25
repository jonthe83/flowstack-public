<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dwd.php';
require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';
require_once dirname(__DIR__) . '/mail_provider/GoogleMailProvider.php';

/**
 * Tickjobbet «google_intag» (Mejlkonton, Google-polling): kund > 1 med kopplade Google-brevlådor läser nya mejl (bara GET history, messages.get
 * och profile via FlowGoogleMailProvider::pollNew) och tar in dem i kundens Inkorg. Bara intag: ingen offert, ombokning, stängning eller utskick
 * (flow_inkorg_ingest direkt, aldrig flow_graph_ingest_message, som är knuten till M365-konton och Graph-bilagor, så kund 1:s väg är orörd).
 * Stängt (inget HTTP, ingen skrivning, bara en billig läsning av mail_accounts) tills kunden kopplat: utan google-dwd.json, för kund 1, eller utan
 * en synlig Google-rad med status ok och connected_at. Domänbeviset kontrolleras av adaptern före HTTP. Tenanten är den aktiva (ticken byter per
 * kund) och tas ur raden i frågan, aldrig ur request. Loggar aldrig mejlinnehåll.
 * pollNew får tickens tidsgräns (jobbets budget eller tickens deadline, den som är först) och slutar mellan två mejl; cursorn flyttas bara över färdiga poster.
 * shortcut: högst en historysida (100 poster) per brevlåda och tick; öka om en kö efter ett avbrott svälter.
 */

/**
 * Brevlådor som får pollas nu: kundens egna synliga Google-rader med status ok, mejl på och giltigt connected_at (golvet, unix i 'floor').
 * Tom när steget är stängt. Läsfel ger tom lista (fail closed).
 *
 * @return list<array<string, mixed>>
 */
function flow_google_intake_rows(?PDO $pdo = null): array
{
    $tenant = flow_tenant_config_tenant();
    if ($tenant <= 1 || !flow_google_dwd_enabled()) {
        return [];
    }
    try {
        $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        if (!$pdo instanceof PDO) {
            return [];
        }
        $out = [];
        foreach ((new FlowMailAccountsRepository($pdo))->listForTenant($tenant) as $a) {
            $floor = trim((string) $a['connected_at']) === '' ? false : strtotime((string) $a['connected_at'] . ' UTC');
            if ($a['provider'] === 'google' && $a['status'] === 'ok' && $a['hidden_at'] === null && $a['feat_mail'] === 1 && (int) $a['tenant_id'] === $tenant && $floor !== false) {
                $out[] = $a + ['floor' => $floor];
            }
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Tar in ett normaliserat Gmail-meddelande (Graph-formen) som en tråd hos aktiva kunden. Idempotent: id är en hash av Message-ID + kundsuffix
 * (samma mejl hos två kunder krockar aldrig), omkörning ger duplicate. Före connected_at och utkast tas inte in (ok utan intag).
 *
 * @param array<string, mixed> $row kontoraden från flow_google_intake_rows
 * @param array<string, mixed> $g
 * @return array<string, mixed>
 */
function flow_google_intake_message(array $row, array $g, bool $junk = false): array
{
    $tenant = (int) $row['tenant_id'];
    if ($tenant <= 1 || $tenant !== flow_tenant_config_tenant()) {
        return ['ok' => false, 'error' => 'tenant'];
    }
    if (!empty($g['isDraft'])) {
        return ['ok' => true, 'skipped' => 'draft'];
    }
    $ts = strtotime((string) ($g['receivedDateTime'] ?? ''));
    if ($ts === false || $ts < (int) $row['floor']) {
        return ['ok' => true, 'before_connected' => true]; // inte 'skipped': adaptern stoppar cursorn vid skipped ≠ draft
    }
    $from = (string) ($g['from']['emailAddress']['address'] ?? '');
    if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        // Går aldrig att ta in och skulle annars blockera brevlådan för alltid. Loggas (utan innehåll), cursorn får gå vidare.
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'google intag: mejl utan giltig avsändare hoppades över tenant=' . $tenant, ['level' => 'error', 'dedupe_seconds' => 3600]);
        }

        return ['ok' => true, 'invalid_from' => true];
    }
    // no_auto får aldrig utebli: laddas här (inte överst i en delad fil) och saknas funktionen ger mejlet fel före intaget, så cursorn står kvar.
    require_once dirname(__DIR__) . '/inkorg_graph.php';
    if (!function_exists('flow_graph_mark_no_auto') || (PHP_SAPI === 'cli' && !empty($GLOBALS['_FLOW_GOOGLE_NO_AUTO_MISSING']))) {
        return ['ok' => false, 'error' => 'no_auto'];
    }
    $gid = (string) ($g['id'] ?? '');
    $mid = trim((string) ($g['internetMessageId'] ?? ''), '<> ');
    $mid = $mid !== '' ? $mid : 'gmail-' . $gid . '@gmail.flow';
    $idSeed = $mid . '.t' . $tenant;
    $conv = (string) ($g['conversationId'] ?? '');
    $known = flow_inkorg_get(substr(hash('sha256', $idSeed), 0, 16));
    if ($junk && is_array($known)) {
        return ['ok' => true, 'duplicate' => true]; // ett ärende i Inkorgen göms aldrig av att mejlet hamnat i skräpposten
    }
    $headers = [];
    $authSeen = false;
    foreach ((array) ($g['internetMessageHeaders'] ?? []) as $h) {
        $n = (string) ($h['name'] ?? '');
        $key = strtolower($n);
        if (!in_array($key, ['in-reply-to', 'references', 'list-unsubscribe', 'list-unsubscribe-post', 'list-id', 'precedence', 'auto-submitted', 'reply-to', 'delivered-to', 'authentication-results', 'x-flow-test'], true)) {
            continue;
        }
        if ($key === 'authentication-results') {
            if ($authSeen) {
                continue; // bara översta raden är mottagarens egen, lägre kan avsändaren ha skrivit
            }
            $authSeen = true;
        }
        $headers[$n] = (string) ($h['value'] ?? '');
    }
    $to = implode(', ', array_map(static fn ($x): string => (string) ($x['emailAddress']['address'] ?? ''), (array) ($g['toRecipients'] ?? [])));
    $res = flow_inkorg_ingest([
        'message_id' => $mid,
        'internet_message_id' => $mid,
        'id_seed' => $idSeed,
        'from' => $from,
        'from_name' => (string) ($g['from']['emailAddress']['name'] ?? ''),
        'to' => trim($to !== '' ? $to : (string) $row['address']),
        'subject' => (string) ($g['subject'] ?? ''),
        'date' => (string) $g['receivedDateTime'],
        'received_at' => (string) $g['receivedDateTime'],
        'headers' => $headers,
        'body_text' => (string) ($g['body']['content'] ?? ''),
        'source' => ($junk ? 'graph-skrappost-' : 'graph-') . (string) $row['company_id'], // samma källnamn som Graph-intaget: id_seed och listor känner igen det
        'thread_key' => $junk ? 'g-' . substr(hash('sha256', $idSeed . ':skrappost'), 0, 16) : 'g-' . substr(hash('sha256', $conv !== '' ? 'gmail:' . $conv . ':t' . $tenant : $idSeed), 0, 16),
        // Inget graph_id, graph_mailbox eller graph_conversation_id: bilagor hämtas aldrig via Graph för en Google-adress.
    ] + ($junk ? ['junk' => 1, 'company' => (string) $row['company_id']] : []));
    if ($junk) {
        return $res; // flow_inkorg_junk_store har redan satt no_auto
    }
    if (is_array($known) && flow_inkorg_junk_message($known) && !empty($res['duplicate'])) {
        flow_inkorg_junk_release((string) $known['thread_id'], [$known]); // mejlet ligger nu i inkorgen
    }
    if ($res['ok'] ?? false) { // även duplicate: en krasch mellan intag och märkning ska läka vid omkörning (märkningen tål omkörning)
        flow_graph_mark_no_auto((string) ($res['id'] ?? ''), (string) ($res['thread_id'] ?? ''));
    }

    return $res;
}

/**
 * Skräpposten i Gmail (SPAM), var femte minut efter inkorgen. Eget läge i graph_state['gmail_junk'][<adress>], aldrig mail_accounts.sync_cursor.
 * Första gången 14 dagar bakåt (aldrig före connected_at), högst FLOW_JUNK_BACKFILL_PAGES sidor. Kastar aldrig.
 * shortcut: Google-åtkomsten får inte ändra etiketter, så flytt i Flowstack syns inte i Gmail; kräver scopet gmail.modify.
 *
 * @param array<string, mixed> $row kontoraden från flow_google_intake_rows
 */
function flow_google_junk_tick(array $row, float $deadline): int
{
    $timeUp = static fn (): bool => $deadline - microtime(true) < 1.0;
    try {
        require_once dirname(__DIR__) . '/inkorg_graph.php';
        $key = (string) $row['address'];
        $s = (array) (flow_graph_state()['gmail_junk'][$key] ?? []);
        if ($timeUp() || (int) ($s['next_at'] ?? 0) > time()) {
            return 0;
        }
        unset($s['next_at']);
        $s['started'] = (int) ($s['started'] ?? time());
        $after = max((int) $row['floor'], (int) ($s['after'] ?? 0), $s['started'] - FLOW_JUNK_BACKFILL_DAYS * 86400);
        $acct = ['address' => $key, 'company' => (string) $row['company_id']];
        $p = new FlowGoogleMailProvider(null, $deadline);
        $r = $p->spamIds($acct, $after, (string) ($s['page'] ?? ''), FLOW_JUNK_PAGE_SIZE);
        $s['next_at'] = time() + FLOW_JUNK_INTERVAL_SEC;
        if (!$r['ok']) {
            if (($r['error'] ?? '') !== 'okänt konto') { // domänen inte verifierad: inget HTTP, inget fel
                flow_inkorg_junk_log('gmail lista');
            }
            unset($s['page']);
        } else {
            unset($s['next_at']);
            $page = flow_junk_page($s, $r['ids'], static function (string $id) use ($p, $acct, $row): array {
                $f = $p->fetchMessage($acct, $id);

                return $f['ok'] ? flow_google_intake_message($row, $f['message'], true) : ['ok' => ($f['code'] ?? 0) === 404];
            }, $timeUp);
            if ($page && $r['next'] !== '' && (int) ($s['pages'] ?? 0) + 1 < FLOW_JUNK_BACKFILL_PAGES) {
                $s['page'] = $r['next'];
                $s['pages'] = (int) ($s['pages'] ?? 0) + 1;
            } elseif ($page) {
                $s = ['after' => $s['started'] - 600, 'next_at' => time() + FLOW_JUNK_INTERVAL_SEC, 'seen' => (int) ($s['seen'] ?? 0)];
            }
        }
        $seen = (int) ($s['seen'] ?? 0);
        unset($s['seen']);
        flow_graph_state_update(static function (array &$d) use ($key, $s): bool {
            $d['gmail_junk'][$key] = $s;

            return true;
        });

        return $seen;
    } catch (Throwable $e) {
        error_log('tick google_intag skrappost ' . $e::class); // aldrig meddelandetext

        return 0;
    }
}

/**
 * Ett varv för aktiva kunden över redan hämtade rader (flow_google_intake_rows). Ett fel hos en brevlåda stoppar inte nästa.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{count: int, skipped?: string, error?: string}
 */
function flow_google_intake_tick(array $rows, float $deadline): array
{
    $deadline = min($deadline, microtime(true) + (flow_tick_job_budgets()['google_intag'] ?? 4.0));
    $count = 0;
    $error = '';
    $skipped = '';
    foreach ($rows as $row) {
        if ($deadline - microtime(true) < 1.0) {
            $skipped = 'tidsgrans';
            break;
        }
        try {
            $p = new FlowGoogleMailProvider(static fn (string $co, array $m): array => flow_google_intake_message($row, $m), $deadline);
            $r = $p->pollNew(['address' => (string) $row['address'], 'company' => (string) $row['company_id']], 1);
            if (!empty($r['ok'])) {
                $count += (int) ($r['ingested'] ?? 0);
                if (!empty($r['partial'])) {
                    $skipped = 'tidsgrans';
                }
            } elseif (($r['error'] ?? '') !== 'okänt konto') { // okänt konto = domänen inte verifierad (inget HTTP gjordes)
                $error = 'fel';
            }
        } catch (Throwable $e) {
            error_log('tick google_intag ' . $e::class); // aldrig meddelandetext
            $error = 'fel';
        }
    }
    foreach ($rows as $row) {
        $count += flow_google_junk_tick($row, $deadline); // efter alla inkorgar, bara med tid över
    }

    return ['count' => $count] + ($error !== '' ? ['error' => $error] : []) + ($skipped !== '' ? ['skipped' => $skipped] : []);
}
