<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: E-signering som källa (src esign, etikett «E-signering»). Modulnyckel: fullmakter. Läser bara; testdokument och borttagna visas inte.
 * Bara dokument som den inloggade laddat upp eller skickat, eller som saknar avsändare (samma tanke som oägda affärer).
 *  - nekat de senaste 14 dygnen: Idag
 *  - går ut inom 3 dygn: Idag
 *  - väntar på signatur: Idag när tre dygn gått sedan utskicket, dessförinnan Kommande på den dagen
 * Raden försvinner när dokumentet signeras, återkallas, tas bort eller går ut. Tak 10 rader + «Visa alla i E-signering».
 *
 * Påminn: bara efter bekräftelse i menyn. dashboard_attgora_esign_remind() anropar E-signeringens egen «Påmin nu» (flow_esign_remind_now),
 * som går genom utskicksspärren, loggar händelsen och stoppar en ny påminnelse inom 60 sekunder. Ingen egen utskickskod här.
 */

const DASHBOARD_ATTGORA_ESIGN_LIMIT = 10;
const DASHBOARD_ATTGORA_ESIGN_SCAN = 200; // shortcut: de 200 senast skapade öppna dokumenten, sida igenom fler om en kund får så många samtidigt
const DASHBOARD_ATTGORA_ESIGN_WAIT_DAYS = 3;
const DASHBOARD_ATTGORA_ESIGN_DECLINED_DAYS = 14;

function dashboard_attgora_esign_load(): void
{
    require_once __DIR__ . '/datastore.php'; // flow_data_pdo(): utan den hittas inget dokument och Påminn nekas
    require_once __DIR__ . '/esign.php';
    require_once __DIR__ . '/esign_store.php';
    require_once dirname(__DIR__) . '/fullmakt/lib/status.php';
}

/** Mitt dokument, eller ett utan känd avsändare. @param array<string,mixed> $doc */
function dashboard_attgora_esign_mine(array $doc): bool
{
    foreach (['uploaded_by', 'uploaded_by_id', 'uploaded_by_email', 'uploaded_by_name', 'sent_by', 'sent_by_id', 'sent_by_email', 'sent_by_name'] as $k) {
        if (trim((string) ($doc[$k] ?? '')) !== '') {
            return flow_esign_doc_is_mine($doc);
        }
    }

    return true;
}

/**
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_esign(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => flow_url('index.php?p=fullmakter')];
    $pdo = $ctx['pdo'] ?? null;
    if (!$pdo instanceof PDO || (string) ($ctx['me_id'] ?? '') === '') { // fail-closed utan känd person
        return $out;
    }
    dashboard_attgora_esign_load();
    $now = $ctx['now'];
    $today = $now->format('Y-m-d');
    $local = static fn (int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone($now->getTimezone())->format('Y-m-d H:i:s');
    $rows = [];
    foreach (FullmaktRepository::on($pdo)->openRows(DASHBOARD_ATTGORA_ESIGN_SCAN) as $r) {
        $doc = json_decode((string) $r['payload'], true);
        if (!is_array($doc)) {
            continue;
        }
        $doc = ['token' => (string) $r['token'], 'status' => strtolower((string) $r['status'])] + $doc + ['created_at' => (string) $r['created_at']];
        if (flow_esign_is_deleted($doc) || flow_esign_doc_is_test($doc) || !dashboard_attgora_esign_mine($doc)) {
            continue;
        }
        $name = flow_esign_card_name($doc);
        $title = flow_esign_card_title($doc);
        $declined = $doc['status'] === 'declined';
        $ts = flow_esign_doc_time($doc, $declined ? ['declined_at', 'sent_at', 'created_at'] : ['sent_at', 'created_at']);
        if ($ts === null) {
            continue;
        }
        $at = $local($ts);
        $day = $today;
        if ($declined) {
            if ($ts < $now->getTimestamp() - DASHBOARD_ATTGORA_ESIGN_DECLINED_DAYS * 86400) {
                continue;
            }
            [$head, $sub, $when] = ['Nekat: ' . $title, $name . ' · nekade att signera', dashboard_attgora_when($at, $now, false)];
        } else {
            $exp = fullmakt_expires_at($doc);
            if ($exp !== null && $exp <= $now) {
                continue; // utgånget
            }
            $sub = $name . ' · skickat ' . dashboard_attgora_day_label(substr($at, 0, 10));
            $expDay = $exp !== null ? substr($local($exp->getTimestamp()), 0, 10) : '';
            if ($expDay !== '' && $expDay <= $now->modify('+' . DASHBOARD_ATTGORA_ESIGN_WAIT_DAYS . ' days')->format('Y-m-d')) {
                [$head, $when] = ['Går ut snart: ' . $title, $expDay === $today ? 'idag' : dashboard_attgora_day_label($expDay)];
            } else {
                $day = max($today, $now->setTimestamp($ts)->modify('+' . DASHBOARD_ATTGORA_ESIGN_WAIT_DAYS . ' days')->format('Y-m-d'));
                [$head, $when] = ['Väntar på signatur: ' . $title, $day > $today ? dashboard_attgora_day_label($day) : dashboard_attgora_when($at, $now, false)];
            }
        }
        $rows[] = [
            'doc' => $doc,
            'item' => [
                'key' => 'esign:' . flow_esign_public_id($doc),
                'src' => 'esign',
                'src_label' => 'E-signering',
                'kund' => $name,
                'group' => $day === $today ? 'today' : 'upcoming',
                'title' => $head,
                'sub' => $sub,
                'when' => $when,
                'at' => $day . ' 00:00:00',
                'day' => $day,
                'actions' => [['kind' => 'link', 'href' => flow_url('index.php?' . http_build_query(['p' => 'fullmakter', 'kort' => flow_esign_public_id($doc)])), 'label' => 'Öppna']],
            ],
        ];
    }
    usort($rows, static fn (array $a, array $b): int => [$a['item']['at'], $a['item']['key']] <=> [$b['item']['at'], $b['item']['key']]);
    $out['more'] = count($rows) > DASHBOARD_ATTGORA_ESIGN_LIMIT;
    $rows = array_slice($rows, 0, DASHBOARD_ATTGORA_ESIGN_LIMIT);
    $live = array_filter(array_column($rows, 'doc'), static fn (array $d): bool => $d['status'] !== 'declined' && flow_esign_is_v2($d));
    $waiting = flow_esign_waiting_signers(array_values(array_column($live, 'token')));
    foreach ($rows as $r) {
        $to = $waiting[$r['doc']['token']] ?? [];
        if ($to !== []) {
            array_unshift($r['item']['actions'], ['kind' => 'esign_remind', 'action' => 'attgora.esign_remind', 'id' => flow_esign_public_id($r['doc']), 'to' => array_column($to, 'name')]);
        }
        $out['items'][] = $r['item'];
    }

    return $out;
}

/**
 * Skickar påminnelsen till dem som har fått länken och inte signerat. Dokumentet slås upp hos kunden och måste vara mitt, precis som raden.
 * Ger texten till sidan (tillåten i flow_flash_text).
 */
function dashboard_attgora_esign_remind(string $publicId): string
{
    if (!flow_app_module_on('fullmakter') || (function_exists('flow_egna_me_id') ? flow_egna_me_id() : '') === '') {
        return 'Namnet saknas.';
    }
    dashboard_attgora_esign_load();
    require_once __DIR__ . '/esign_reminders.php';
    flow_esign_boot_store();
    $doc = flow_esign_find($publicId)[1] ?? null;
    if (!is_array($doc) || flow_esign_is_deleted($doc) || !dashboard_attgora_esign_mine($doc)) {
        return 'Namnet saknas.';
    }
    $codes = [];
    foreach (flow_esign_waiting_signers([(string) $doc['token']])[(string) $doc['token']] ?? [] as $s) {
        $codes[] = flow_esign_remind_now($doc, $s['id']);
    }
    $sent = array_intersect($codes, ['pamind', 'koad']);

    return match (true) {
        $codes === [] => 'Påminnelsen kunde inte skickas.',
        array_intersect($codes, ['pamind', 'koad', 'nyss']) !== [] && array_diff($codes, ['pamind', 'koad', 'nyss']) !== [] => 'Alla påminnelser kunde inte skickas.',
        in_array('koad', $sent, true) => 'Påminnelsen är köad och skickas tidigast om 5 minuter.',
        $sent !== [] => 'Påminnelsen är skickad.',
        in_array('nyss', $codes, true) => 'En påminnelse skickades nyss. Vänta en stund.',
        default => 'Påminnelsen kunde inte skickas.',
    };
}
