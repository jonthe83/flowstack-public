<?php

declare(strict_types=1);

/**
 * Slå ihop två ärenden för hand (Inkorg, grundapparnas kö punkt 6).
 *
 * K = det öppna ärendet som behålls, X = ärendet som slås ihop. Båda måste finnas i aktuell tenant (alla frågor går
 * genom butikens tenant-villkor). Mejlen KOPIERAS in i K (id «mg-…», merged_from = X), originalen i X rörs inte, så att
 * X i papperskorgen visar alla sina mejl och återställningen (inkorg.restore → flow_inkorg_unmerge_if_merged) ger ett
 * helt ärende igen. Nya svar på X:s mejl följer merged_into till K (flow_inkorg_merge_redirect, anropas i ingest).
 * Inget skickas härifrån.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Taket skyddar transaktionen: fler mejl än så (K + X) slås inte ihop. */
const FLOW_INKORG_MERGE_MAX_MESSAGES = 300;
const FLOW_INKORG_MERGE_CANDIDATE_MAX = 20;

function flow_inkorg_merge_store(): FlowPdoInkorgStore
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        throw new InvalidArgumentException('Ärenden kan bara slås ihop med SQL-lagring.');
    }

    return $store;
}

/** Tidigaste mejltiden (unix) i en mejllista. Tomt ärende är aldrig äldst. */
function flow_inkorg_merge_first_at(array $msgs): int
{
    $first = PHP_INT_MAX;
    foreach ($msgs as $m) {
        $ts = strtotime((string) (is_array($m) ? ($m['received_at'] ?? '') : ''));
        if ($ts !== false && $ts < $first) {
            $first = $ts;
        }
    }

    return $first;
}

/**
 * Rubriken efter sammanslagning: den från det äldsta ärendet (lägst first_at). Lika tid: det behållna.
 *
 * @param array{first_at:int,subject:string} $keep
 * @param array{first_at:int,subject:string} $other
 * @return array{subject:string,older:string} older = «keep» eller «other»
 */
function flow_inkorg_merge_older_subject(array $keep, array $other): array
{
    $otherOlder = (int) ($other['first_at'] ?? PHP_INT_MAX) < (int) ($keep['first_at'] ?? PHP_INT_MAX);

    return [
        'subject' => flow_inkorg_custom_subject_clean((string) ($otherOlder ? $other['subject'] : $keep['subject'])),
        'older' => $otherOlder ? 'other' : 'keep',
    ];
}

/** Rubrik ur lagrade rader (samma regel som flow_inkorg_display_subject, men utan att bygga en trådrad). */
function flow_inkorg_merge_subject_of(array $msgs, array $meta): string
{
    $custom = flow_inkorg_custom_subject_clean((string) ($meta['custom_subject'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }
    $first = $msgs === [] ? [] : (array) $msgs[array_key_first($msgs)];

    return trim((string) ($first['subject'] ?? ''));
}

function flow_inkorg_merge_copy_id(string $keepTid, string $origId): string
{
    return 'mg-' . substr(hash('sha256', $keepTid . "\n" . $origId), 0, 24);
}

/**
 * Nytt mejl till ett ihopslaget ärende hamnar i det behållna (högst tre hopp, målet måste finnas, aldrig tillbaka till sig självt).
 * Läser bara trådmeta i aktuell tenant. Utan SQL-lager: oförändrat id.
 */
function flow_inkorg_merge_redirect(string $tid): string
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($tid === '' || !$store instanceof FlowPdoInkorgStore) {
        return $tid;
    }
    $cur = $tid;
    for ($hop = 0; $hop < 3; $hop++) {
        $meta = $store->threadsByIds([$cur])[$cur] ?? null;
        $to = is_array($meta) ? trim((string) ($meta['merged_into'] ?? '')) : '';
        if ($to === '' || $to === $cur || $to === $tid || !isset($store->threadsByIds([$to])[$to])) {
            break;
        }
        $cur = $to;
    }

    return $cur;
}

/** @return array<string, mixed> */
function flow_inkorg_merge_note(string $body, string $by): array
{
    return [
        'id' => 'd-' . bin2hex(random_bytes(6)), 'kind' => 'note', 'body' => $body, 'cc' => [], 'status_after' => '',
        'author' => $by, 'source' => 'manual', 'state' => 'note', 'for_message' => '', 'created_at' => date('c'), 'merge_note' => true,
    ];
}

/**
 * Slår ihop $otherTid in i $keepTid. Alla kontroller görs innan något skrivs, skrivningen är en transaktion.
 *
 * @return array{keep:string,other:string,copied:int,subject:string,other_subject:string,older:string,already:bool}
 */
function flow_inkorg_merge_threads(string $keepTid, string $otherTid, string $by): array
{
    $keepTid = trim($keepTid);
    $otherTid = trim($otherTid);
    if ($keepTid === '' || $otherTid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    if ($keepTid === $otherTid) {
        throw new InvalidArgumentException('Välj ett annat ärende än det öppna.');
    }
    $store = flow_inkorg_merge_store();
    // Tenant: båda måste hittas i aktuell tenant innan något annat prövas. Ett annat kundföretags id ger «finns inte».
    $keepRow = flow_inkorg_thread_one($keepTid);
    $otherRow = flow_inkorg_thread_one($otherTid);
    if (!is_array($keepRow) || !is_array($otherRow) || !flow_inkorg_thread_row_allowed($keepRow) || !flow_inkorg_thread_row_allowed($otherRow)) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    foreach ([$keepTid, $otherTid] as $tid) {
        if (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid)) {
            throw new InvalidArgumentException('Importerade ärenden kan inte slås ihop.');
        }
        flow_inkorg_require_thread_company($tid);
        flow_inkorg_history_locked($tid);
    }
    $by = trim($by) !== '' ? trim($by) : 'personal';
    $out = ['keep' => $keepTid, 'other' => $otherTid, 'copied' => 0, 'subject' => '', 'other_subject' => '', 'older' => 'keep', 'already' => false];
    $store->writeAtomic(static function () use ($store, $keepTid, $otherTid, $by, &$out): array {
        $km = $store->findMessagesByThread($keepTid);
        $om = $store->findMessagesByThread($otherTid);
        $metas = $store->threadsByIds([$keepTid, $otherTid]);
        if (($km === [] && !isset($metas[$keepTid])) || ($om === [] && !isset($metas[$otherTid]))) {
            throw new InvalidArgumentException('Ärendet finns inte.');
        }
        $kmeta = (array) ($metas[$keepTid] ?? ['status' => 'open', 'tags' => []]);
        $ometa = (array) ($metas[$otherTid] ?? ['status' => 'open', 'tags' => []]);
        if (trim((string) ($ometa['merged_into'] ?? '')) === $keepTid) {
            $out['already'] = true; // dubbelklick: redan ihopslaget, inget mer skrivs

            return [];
        }
        if (trim((string) ($kmeta['deleted_at'] ?? '')) !== '' || trim((string) ($ometa['deleted_at'] ?? '')) !== '') {
            throw new InvalidArgumentException('Ärendet ligger i papperskorgen och kan inte slås ihop.');
        }
        if (trim((string) ($kmeta['merged_into'] ?? '')) !== '' || trim((string) ($ometa['merged_into'] ?? '')) !== '') {
            throw new InvalidArgumentException('Ärendet är redan ihopslaget med ett annat.');
        }
        if ((array) ($ometa['merge_log'] ?? []) !== []) {
            throw new InvalidArgumentException('Ärendet har själv slagits ihop med andra och kan inte slås in i ett annat.');
        }
        if (count($km) + count($om) > FLOW_INKORG_MERGE_MAX_MESSAGES) {
            throw new InvalidArgumentException('För många mejl för att slå ihop (högst ' . FLOW_INKORG_MERGE_MAX_MESSAGES . ').');
        }
        $keepSubject = flow_inkorg_merge_subject_of($km, $kmeta);
        $otherSubject = flow_inkorg_merge_subject_of($om, $ometa);
        $pick = flow_inkorg_merge_older_subject(
            ['first_at' => flow_inkorg_merge_first_at($km), 'subject' => $keepSubject],
            ['first_at' => flow_inkorg_merge_first_at($om), 'subject' => $otherSubject]
        );
        $copied = 0;
        foreach ($om as $m) {
            $orig = trim((string) ($m['id'] ?? ''));
            if ($orig === '') {
                continue;
            }
            $copy = $m;
            $copy['id'] = flow_inkorg_merge_copy_id($keepTid, $orig);
            $copy['thread_id'] = $keepTid;
            $copy['merged_from'] = $otherTid;
            $copy['merged_src'] = $orig;
            $store->upsertMessage($copy['id'], $copy); // annan tenants rad med samma id ger nyckelfel (KOM-34): hela skrivningen rullas tillbaka
            $copied++;
        }
        $drafts = array_values((array) ($kmeta['drafts'] ?? []));
        $have = [];
        foreach ($drafts as $d) {
            $have[(string) (is_array($d) ? ($d['id'] ?? '') : '')] = true;
        }
        foreach ((array) ($ometa['drafts'] ?? []) as $d) {
            if (!is_array($d) || !empty($d['merge_note']) || !(($d['state'] ?? '') === 'sent' || ($d['kind'] ?? '') === 'note')) {
                continue; // osända utkast kan inte skickas från fel ärende
            }
            $d['id'] = 'mg-' . substr(hash('sha256', $keepTid . "\n" . (string) ($d['id'] ?? '')), 0, 24);
            if (isset($have[$d['id']])) {
                continue;
            }
            unset($d['send_key']);
            $d['merged_from'] = $otherTid;
            $drafts[] = $d;
        }
        $now = date('c');
        $log = (array) ($kmeta['merge_log'] ?? []);
        $log[$otherTid] = ['at' => $now, 'by' => $by, 'subject_before' => (string) ($kmeta['custom_subject'] ?? ''), 'subject_set' => '', 'copied' => $copied];
        if ($pick['older'] === 'other' && $pick['subject'] !== '') {
            $kmeta['custom_subject'] = $pick['subject'];
            $log[$otherTid]['subject_set'] = $pick['subject'];
        }
        $stamp = date('Y-m-d H:i');
        $drafts[] = flow_inkorg_merge_note($by . ' slog ihop ärendet «' . $otherSubject . '» hit ' . $stamp . '.', $by);
        $kmeta['drafts'] = $drafts;
        $kmeta['merge_log'] = $log;
        $kmeta['updated_at'] = $now;
        $store->upsertThread($keepTid, $kmeta);
        $odrafts = array_values((array) ($ometa['drafts'] ?? []));
        $odrafts[] = flow_inkorg_merge_note('Sammanslaget in i «' . ($pick['subject'] !== '' ? $pick['subject'] : $keepSubject) . '» av ' . $by . ' ' . $stamp . '. Återställ från papperskorgen för att få det som eget ärende igen.', $by);
        $ometa['drafts'] = $odrafts;
        $ometa['deleted_at'] = $now;
        $ometa['deleted_by'] = 'sammanslagen:' . $by;
        $ometa['merged_into'] = $keepTid;
        $ometa['updated_at'] = $now;
        $store->upsertThread($otherTid, $ometa);
        $out['copied'] = $copied;
        $out['subject'] = $pick['subject'] !== '' ? $pick['subject'] : $keepSubject;
        $out['other_subject'] = $otherSubject;
        $out['older'] = $pick['older'];

        return [$keepTid, $otherTid];
    });

    return $out;
}

/**
 * Efter inkorg.restore: var ärendet ihopslaget tas kopiorna i det behållna bort (originalen finns kvar), rubriken
 * återställs om ingen ändrat den sedan, och ärendet är ett eget igen. Svar som kom efter sammanslagningen stannar i K.
 */
function flow_inkorg_unmerge_if_merged(string $tid): bool
{
    $tid = trim($tid);
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($tid === '' || !$store instanceof FlowPdoInkorgStore) {
        return false;
    }
    $meta = $store->threadsByIds([$tid])[$tid] ?? null;
    $keepTid = is_array($meta) ? trim((string) ($meta['merged_into'] ?? '')) : '';
    if ($keepTid === '') {
        return false;
    }
    $store->writeAtomic(static function () use ($store, $tid, $keepTid): array {
        $metas = $store->threadsByIds([$tid, $keepTid]);
        $xmeta = (array) ($metas[$tid] ?? []);
        $now = date('c');
        if (isset($metas[$keepTid])) {
            $kmeta = (array) $metas[$keepTid];
            foreach ($store->findMessagesByThread($keepTid) as $m) {
                if ((string) ($m['merged_from'] ?? '') === $tid && (string) ($m['id'] ?? '') !== '') {
                    $store->deleteMessage((string) $m['id']); // härledd kopia; originalet ligger kvar i X
                }
            }
            $kmeta['drafts'] = array_values(array_filter((array) ($kmeta['drafts'] ?? []), static fn ($d): bool => !is_array($d) || (string) ($d['merged_from'] ?? '') !== $tid));
            $log = (array) ($kmeta['merge_log'] ?? []);
            $entry = (array) ($log[$tid] ?? []);
            unset($log[$tid]);
            if ($log === []) {
                unset($kmeta['merge_log']);
            } else {
                $kmeta['merge_log'] = $log;
            }
            $set = (string) ($entry['subject_set'] ?? '');
            if ($set !== '' && (string) ($kmeta['custom_subject'] ?? '') === $set) {
                if ((string) ($entry['subject_before'] ?? '') === '') {
                    unset($kmeta['custom_subject']);
                } else {
                    $kmeta['custom_subject'] = (string) $entry['subject_before'];
                }
            }
            $kmeta['updated_at'] = $now;
            $store->upsertThread($keepTid, $kmeta);
        }
        unset($xmeta['merged_into']);
        $xmeta['updated_at'] = $now;
        $store->upsertThread($tid, $xmeta);

        return [$tid, $keepTid];
    });
    // Ingest kan ha bundit X:s Graph-konversation till K medan ärendena var ihopslagna: tillbaka till X, men bara de som pekar på K.
    $convs = [];
    foreach ($store->findMessagesByThread($tid) as $m) {
        $c = trim((string) ($m['graph_conversation_id'] ?? ''));
        if ($c !== '') {
            $convs[$c] = true;
        }
    }
    if ($convs !== [] && function_exists('flow_graph_state_update')) {
        flow_graph_state_update(static function (array &$d) use ($convs, $tid, $keepTid): bool {
            $changed = false;
            foreach (array_keys($convs) as $c) {
                if (($d['conv'][$c] ?? '') === $keepTid) {
                    $d['conv'][$c] = $tid;
                    $changed = true;
                }
            }

            return $changed;
        });
    }

    return true;
}

function flow_inkorg_merge_when(string $raw): string
{
    $ts = strtotime($raw);
    if ($ts === false) {
        return '';
    }
    $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];

    return (int) date('j', $ts) . ' ' . $mon[(int) date('n', $ts) - 1] . ' ' . date('H:i', $ts);
}

function flow_inkorg_merge_clip(string $text, int $max): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

    return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
}

/**
 * Kort beskrivning av ett ärende för dialogen (förslag och «Efter sammanslagningen»). Bara läsning.
 *
 * @param array<string, mixed> $row trådrad från flow_inkorg_thread_one/openThreads
 * @return array<string, mixed>
 */
function flow_inkorg_merge_summary(array $row): array
{
    $msgs = array_values(array_filter((array) ($row['messages'] ?? []), 'is_array'));
    $timeline = [];
    foreach ($msgs as $m) {
        $note = function_exists('flow_inkorg_row_is_note') && flow_inkorg_row_is_note($m);
        $name = trim((string) ($m['from_name'] ?? ''));
        $timeline[] = [
            'at' => (string) ($m['received_at'] ?? ''), 'label' => flow_inkorg_merge_when((string) ($m['received_at'] ?? '')),
            'who' => $name !== '' ? $name : (string) ($m['from'] ?? ''), 'text' => flow_inkorg_merge_clip((string) ($m['body'] ?? ''), 80),
            'kind' => $note ? 'note' : 'mail',
        ];
    }
    foreach ((array) ($row['drafts'] ?? []) as $d) {
        if (!is_array($d) || !(($d['state'] ?? '') === 'sent' || ($d['kind'] ?? '') === 'note')) {
            continue;
        }
        $at = (string) ($d['sent_at'] ?? $d['created_at'] ?? '');
        $timeline[] = [
            'at' => $at, 'label' => flow_inkorg_merge_when($at), 'who' => (string) ($d['author'] ?? ''),
            'text' => flow_inkorg_merge_clip((string) ($d['body'] ?? ''), 80), 'kind' => ($d['kind'] ?? '') === 'note' ? 'note' : 'reply',
        ];
    }
    usort($timeline, static fn (array $a, array $b): int => (strtotime($a['at']) ?: 0) <=> (strtotime($b['at']) ?: 0));
    $last = $msgs === [] ? [] : $msgs[array_key_last($msgs)];
    $first = $msgs === [] ? [] : $msgs[array_key_first($msgs)];
    $who = trim((string) ($first['from_name'] ?? ''));
    $addr = (string) ($first['from'] ?? '');
    $status = (string) ($row['status'] ?? 'open');

    return [
        'id' => (string) ($row['id'] ?? ''),
        'subject' => flow_inkorg_display_subject($row),
        'who' => $who !== '' ? $who . ' <' . $addr . '>' : $addr,
        'last_label' => flow_inkorg_merge_when((string) ($last['received_at'] ?? '')),
        'status_label' => flow_inkorg_statuses()[$status] ?? $status,
        'count' => count($msgs),
        'snippet' => flow_inkorg_merge_clip((string) ($last['body'] ?? ''), 120),
        'first_at' => flow_inkorg_merge_first_at($msgs) === PHP_INT_MAX ? 0 : flow_inkorg_merge_first_at($msgs),
        'last_at' => (string) ($last['received_at'] ?? ''),
        'timeline' => array_slice($timeline, -30),
    ];
}

/**
 * Förslag i dialogen: andra ärenden från samma kontakt (kontakt-id eller avsändaradress) i samma tenant, nyast först.
 * Med $q söks även ämne, namn och adress bland tenantens senaste ärenden. Aldrig K själv, raderade, ihopslagna eller importerade.
 * Skriver ingenting och skickar ingenting.
 *
 * @return array{current:array<string,mixed>,candidates:list<array<string,mixed>>}
 */
function flow_inkorg_merge_candidates(string $tid, string $q = ''): array
{
    $tid = trim($tid);
    $store = flow_inkorg_merge_store();
    $cur = flow_inkorg_thread_one($tid);
    if (!is_array($cur) || !flow_inkorg_thread_row_allowed($cur)) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $emails = [];
    foreach ((array) ($cur['messages'] ?? []) as $m) {
        $from = mb_strtolower(trim((string) (is_array($m) ? ($m['from'] ?? '') : '')));
        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) && !flow_inkorg_own_address($from)) {
            $emails[$from] = true;
        }
    }
    $to = function_exists('flow_inkorg_reply_recipient') ? mb_strtolower(flow_inkorg_reply_recipient($cur)) : '';
    if ($to !== '') {
        $emails[$to] = true;
    }
    $emails = array_slice(array_keys($emails), 0, 8);
    $ids = [];
    $contact = trim((string) ($cur['contact_id'] ?? ''));
    if ($contact !== '') {
        foreach ($store->listForContact($contact, 80) as $r) {
            $ids[(string) ($r['id'] ?? '')] = true;
        }
    }
    foreach ($store->threadIdsByFromAddr($emails) as $id) {
        $ids[(string) $id] = true;
    }
    $q = trim(mb_substr($q, 0, 100));
    if ($q !== '') {
        $needle = mb_strtolower($q);
        foreach ((new ThreadRepository($store->pdo()))->recentForSearch(300) as $r) {
            $row = json_decode((string) ($r['row_json'] ?? ''), true);
            $first = is_array($row) && is_array($row['first'] ?? null) ? $row['first'] : [];
            $hay = mb_strtolower((string) ($r['customer_email'] ?? '') . "\n" . (string) ($first['subject'] ?? '') . "\n" . (string) ($row['custom_subject'] ?? '') . "\n" . (string) ($first['from'] ?? '') . "\n" . (string) ($first['from_name'] ?? ''));
            if (str_contains($hay, $needle)) {
                $ids[(string) $r['id']] = true;
            }
        }
    }
    unset($ids[''], $ids[$tid]);
    $ids = array_slice(array_keys($ids), 0, 100);
    $metas = $ids === [] ? [] : $store->threadsByIds($ids);
    $rows = [];
    foreach ($ids === [] ? [] : $store->openThreads($ids) as $row) {
        $id = (string) ($row['id'] ?? '');
        $meta = (array) ($metas[$id] ?? []);
        if ($id === $tid || !empty($row['deleted']) || trim((string) ($meta['deleted_at'] ?? '')) !== ''
            || trim((string) ($meta['merged_into'] ?? '')) !== '' || (array) ($meta['merge_log'] ?? []) !== []
            || !flow_inkorg_thread_row_allowed($row) || (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($id))) {
            continue;
        }
        $rows[] = flow_inkorg_merge_summary($row);
    }
    usort($rows, static fn (array $a, array $b): int => (strtotime((string) $b['last_at']) ?: 0) <=> (strtotime((string) $a['last_at']) ?: 0));
    if ($q !== '') {
        // Sökrutan filtrerar listan: bara träffar på sökordet i ämne, avsändare eller adress.
        $needle = mb_strtolower($q);
        $rows = array_values(array_filter($rows, static fn (array $r): bool => str_contains(mb_strtolower($r['subject'] . "\n" . $r['who'] . "\n" . $r['snippet']), $needle)));
    }

    return ['current' => flow_inkorg_merge_summary($cur), 'candidates' => array_slice($rows, 0, FLOW_INKORG_MERGE_CANDIDATE_MAX)];
}
