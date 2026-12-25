<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, slå på automatik, bakfyllning av utskick och testkörning.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * inbox.enable_auto_quote. dry=1 är standard. Slår bara på auto_quote_enabled.
 * Skickar inget och skriver inte om mallar.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_enable_auto_quote(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $state = flow_auto_quote_enabled_read();
    if (empty($state['ok'])) {
        return $state + ['dry' => $dry ? 1 : 0, 'sent' => 0, 'would_send' => false, 'changed' => 0];
    }
    $on = !empty($state['auto_quote_enabled']);
    if ($dry || $on) {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'auto_quote_enabled' => $on,
            'would_enable' => $on ? 0 : 1,
            'changed' => 0,
            'sent' => 0,
            'would_send' => false,
        ];
    }
    flow_inkorg_locked('settings.json', function (?array $d): array {
        $d = $d ?? [];
        if (!empty($d['auto_quote_enabled']) && $d['auto_quote_enabled'] !== '0') {
            return [true, null];
        }
        $d['auto_quote_enabled'] = true;

        return [true, $d];
    });
    $after = flow_auto_quote_enabled_read();
    $now = !empty($after['ok']) && !empty($after['auto_quote_enabled']);

    return [
        'ok' => $now,
        'dry' => 0,
        'auto_quote_enabled' => $now,
        'would_enable' => 0,
        'changed' => $now ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'error' => $now ? '' : 'auto_quote_enabled sparades inte.',
    ];
}

/**
 * inbox.quote_backfill. dry=1 är standard. Skickar offert bakåt i tiden via flow_auto_quote.
 * Högst 25 lead, de senaste 30 dagarna om inget annat sägs. Ingen adress i klartext.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
/**
 * Leadmejlet i tråden, inte ett senare utgående svar.
 *
 * @param array<string, mixed> $thread
 * @return array<string, mixed>
 */
function flow_inkorg_quote_backfill_lead(array $thread): array
{
    $msgs = [];
    if (is_array($thread['first'] ?? null)) {
        $msgs[] = $thread['first'];
    }
    foreach ((array) ($thread['messages'] ?? []) as $one) {
        if (is_array($one)) {
            $msgs[] = $one;
        }
    }
    $best = [];
    $bestAt = PHP_INT_MAX;
    foreach ($msgs as $msg) {
        $src = (string) ($msg['source'] ?? '');
        $dir = strtolower(trim((string) ($msg['direction'] ?? '')));
        if (str_starts_with($src, 'outbound') || in_array($dir, ['out', 'outgoing', 'outbound'], true)) {
            continue;
        }
        $labels = (array) ($msg['labels'] ?? []);
        $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
        $caseOffer = function_exists('flow_inkorg_lead_case_offer') ? flow_inkorg_lead_case_offer($msg) : '';
        $have = (string) ($labels['offer'] ?? '');
        $offer = in_array($have, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true) ? $have : $caseOffer;
        $leadish = $type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || $caseOffer !== '';
        if (!$leadish || !in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            continue;
        }
        $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? ''));
        $at = $at === false ? PHP_INT_MAX : $at;
        if ($best === [] || $at < $bestAt) {
            $best = $msg;
            $bestAt = $at;
        }
    }

    return $best;
}

function flow_inkorg_quote_backfill(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $days = (int) ($in['days'] ?? 30);
    if ($days < 1) {
        $days = 30;
    }
    if ($days > 365) {
        $days = 365;
    }
    $limit = array_key_exists('limit', $in) ? (int) $in['limit'] : 25;
    if ($limit < 1) {
        $limit = 25;
    }
    if ($limit > 25) {
        $limit = 25;
    }
    $only = trim((string) ($in['thread'] ?? ''));
    $set = flow_auto_settings();
    $cut = time() - $days * 86400;
    $candidates = [];
    if (!function_exists('flow_inkorg_threads')) {
        return ['ok' => false, 'error' => 'ingen inkorg', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'would_send' => false, 'rows' => []];
    }
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread) || !empty($thread['deleted'])) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        if ($tid === '' || ($only !== '' && $tid !== $only)) {
            continue;
        }
        $msg = flow_inkorg_quote_backfill_lead($thread);
        if ($msg === []) {
            continue;
        }
        $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? ''));
        if ($at === false || $at < $cut) {
            continue;
        }
        $labels = (array) ($msg['labels'] ?? []);
        $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
        $caseOffer = function_exists('flow_inkorg_lead_case_offer') ? flow_inkorg_lead_case_offer($msg) : '';
        $have = (string) ($labels['offer'] ?? '');
        $offer = in_array($have, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true) ? $have : $caseOffer;
        $leadish = $type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || $caseOffer !== '';
        if (!$leadish || !in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            continue;
        }
        if (function_exists('flow_inkorg_klassning_says_information') && flow_inkorg_klassning_says_information($msg)) {
            continue;
        }
        $candidates[] = ['at' => $at, 'thread' => $thread, 'msg' => $msg, 'offer' => $offer];
    }
    usort($candidates, static function (array $a, array $b): int {
        return ((int) $b['at']) <=> ((int) $a['at']);
    });
    $rows = [];
    $sent = 0;
    $changed = 0;
    $would = 0;
    $stop = false;
    foreach ($candidates as $cand) {
        if (count($rows) >= $limit || $stop) {
            break;
        }
        $thread = $cand['thread'];
        $msg = $cand['msg'];
        $offer = (string) $cand['offer'];
        $tid = (string) ($thread['id'] ?? '');
        $labels = (array) ($msg['labels'] ?? []);
        $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : flow_company_fallback();
        $assets = flow_auto_quote_assets_ready($offer, $company, $set);
        $name = flow_auto_lead_person_name($msg);
        $ort = flow_auto_lead_place($msg);
        $status = (string) ($thread['status'] ?? 'open');
        $rcpt = flow_auto_customer_email($msg);
        $row = [
            'id' => $tid,
            'name' => $name,
            'product' => ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Sol', 'sol+batteri' => 'Sol+batteri'][$offer] ?? '',
            'ort' => $ort,
            'status' => $status,
            'template' => (int) $assets['template'],
            'pdf' => (int) $assets['pdf'],
            'mall' => ($offer === 'sol' || $offer === 'sol+batteri') ? flow_auto_sol_mall_letter($msg) : '',
            'action' => 'skip',
            'why' => '',
            'masked' => flow_auto_mask_email($rcpt),
            'mailed_at' => '',
            'mailed_thread' => '',
            'would_send' => false,
            'sent' => 0,
        ];
        $skip = '';
        $fromEmail = function_exists('flow_inkorg_klassning_email')
            ? flow_inkorg_klassning_email((string) ($msg['from'] ?? ''))
            : mb_strtolower(trim((string) ($msg['from'] ?? '')));
        $ownMailbox = $fromEmail !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($fromEmail);
        if ($ownMailbox) {
            $skip = 'intern';
        } elseif (function_exists('flow_inkorg_msg_is_test_lead') && flow_inkorg_msg_is_test_lead($msg, $thread)) {
            $skip = 'test';
        } elseif (function_exists('flow_inkorg_klassning_own') && flow_inkorg_klassning_own($msg)) {
            $skip = 'intern';
        } elseif (function_exists('flow_inkorg_klassning_supplier_quiet') && flow_inkorg_klassning_supplier_quiet($msg)) {
            $skip = 'leverantör';
        }
        if ($skip !== '') {
            $row['action'] = 'skip';
            $row['why'] = $skip;
            $rows[] = $row;
            continue;
        }
        $importHold = '';
        if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($thread) || flow_hs_import_frozen($msg))) {
            $importHold = 'importerat ärende';
        }
        $quoteMark = function_exists('flow_inkorg_quote_mark_of') ? flow_inkorg_quote_mark_of($thread) : [];
        if ($importHold === '' && (string) ($quoteMark['source'] ?? '') === 'hs_import') {
            $importHold = 'importerat ärende';
        }
        if ($importHold !== '') {
            $row['action'] = 'hold';
            $row['why'] = $importHold;
            $rows[] = $row;
            continue;
        }
        $quoteTier = function_exists('flow_inkorg_quote_mark_tier') ? flow_inkorg_quote_mark_tier($quoteMark) : 'no';
        if ($quoteTier !== 'no' || (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread))) {
            $row['action'] = 'redan_offert';
            $row['why'] = 'offert finns redan i ärendet';
            $rows[] = $row;
            continue;
        }
        $prior = $rcpt !== '' ? flow_auto_outgoing_recent($rcpt, $days) : ['ok' => false, 'hit' => false, 'why' => 'kundadressen saknas', 'at' => '', 'thread_id' => '', 'masked' => ''];
        if (empty($prior['ok'])) {
            $row['action'] = 'history_unread';
            $row['why'] = flow_auto_mask_text((string) ($prior['why'] ?? 'utgående historik kunde inte läsas'));
            $row['mailed_thread'] = (string) ($prior['thread_id'] ?? '');
            $rows[] = $row;
            continue;
        }
        if (!empty($prior['hit'])) {
            $row['action'] = 'redan_mailad';
            $row['why'] = 'redan mailad';
            $row['mailed_at'] = (string) ($prior['at'] ?? '');
            $row['mailed_thread'] = (string) ($prior['thread_id'] ?? '');
            $rows[] = $row;
            continue;
        }
        if (($offer === 'sol' || $offer === 'sol+batteri') && $company !== 'branch') {
            $mallWhy = flow_auto_sol_mall_why($msg);
            if ($mallWhy !== '') {
                $row['action'] = $dry ? 'would_hold' : 'hold';
                $row['why'] = $mallWhy;
                $row['mall'] = '';
                if (!$dry) {
                    flow_auto_hold_case($thread, $msg, [], $mallWhy, false);
                    $changed++;
                }
                $rows[] = $row;
                continue;
            }
        }
        if ((int) $assets['template'] !== 1 || (int) $assets['pdf'] !== 1) {
            $row['action'] = $dry ? 'would_hold' : 'hold';
            $row['why'] = (string) ($assets['why'] ?? 'mall eller PDF saknas');
            if (!$dry) {
                flow_auto_hold_case($thread, $msg, [], $row['why'], false);
                $changed++;
            }
            $rows[] = $row;
            continue;
        }
        $cap = $rcpt !== '' ? flow_auto_send_cap_why($rcpt) : '';
        if ($cap !== '') {
            if (str_contains($cap, 'kunde inte läsas')) {
                $row['action'] = 'history_unread';
                $row['why'] = 'utgående historik kunde inte läsas';
                $rows[] = $row;
                continue;
            }
            if (str_contains($cap, '30 dagar')) {
                $row['action'] = 'redan_mailad';
                $row['why'] = 'redan mailad';
                $rows[] = $row;
                continue;
            }
            $row['action'] = 'tak';
            $row['why'] = flow_auto_mask_text($cap);
            $rows[] = $row;
            $stop = true;
            continue;
        }
        if ($dry) {
            $row['action'] = 'would_send';
            $row['why'] = 'offert, påminnelse och stängning';
            $row['would_send'] = true;
            $would++;
            $rows[] = $row;
            continue;
        }
        $labels['type'] = 'Ny lead';
        $labels['intent'] = 'kop';
        $labels['offer'] = $offer;
        $floor = (int) ($set['min_confidence'] ?? 70);
        if ((int) ($labels['confidence'] ?? 0) < $floor) {
            $labels['confidence'] = $floor;
        }
        $msg['labels'] = $labels;
        if ((string) ($msg['labels']['offer'] ?? '') !== '' && function_exists('flow_inkorg_klassning_stamp')) {
            $stored = (string) (((array) ($thread['first']['labels'] ?? []))['offer'] ?? '');
            if (!in_array($stored, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
                flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Ny lead', 'kop', $offer);
            }
        }
        $thread['first'] = $msg;
        $res = flow_auto_quote($thread, $msg, $set, [], ['automatic' => true]);
        $action = (string) ($res['action'] ?? '');
        if ($action === 'quoted') {
            if (function_exists('flow_inkorg_klassning_kop_historik')) {
                flow_inkorg_klassning_kop_historik($tid, 'kop-skickad');
            }
            $row['action'] = 'sent';
            $row['why'] = 'offert skickad, påminnelse och stängning';
            $row['status'] = 'closed';
            $row['sent'] = 1;
            $sent++;
            $changed++;
        } elseif ($action === 'redan_mailad' || $action === 'history_unread') {
            $row['action'] = $action;
            $row['why'] = $action === 'redan_mailad' ? 'redan mailad' : flow_auto_mask_text((string) ($res['why'] ?? ''));
            $row['mailed_at'] = (string) ($res['mailed_at'] ?? '');
            $row['mailed_thread'] = (string) ($res['mailed_thread'] ?? '');
        } else {
            $row['action'] = 'hold';
            $row['why'] = flow_auto_mask_text((string) ($res['why'] ?? 'hölls'));
            $changed++;
        }
        $rows[] = $row;
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'days' => $days,
        'limit' => $limit,
        'sent' => $sent,
        'would_send' => $dry && $would > 0,
        'changed' => $dry ? 0 : $changed,
        'rows' => $rows,
    ];
}

/** Enda tillåtna mottagaren för inbox.quote_test. */
function flow_inkorg_quote_test_allow(string $to): bool
{
    return flow_test_recipient_allowed($to);
}

/**
 * @param array<string, mixed> $set
 * @return array{template:int,pdf:int,files:list<string>,body:string,why:string}
 */
function flow_inkorg_quote_test_pack(string $key, string $company, string $offer, array $set, string $variant = ''): array
{
    $pack = flow_inkorg_quote_test_pack_bas($key, $company, $offer, $set, $variant);
    if (!function_exists('flow_offert_mall_id')) {
        require_once dirname(__DIR__) . '/offert_mall_redigera.php';
    }
    $mallId = flow_offert_mall_id($key, $variant);
    $mall = $mallId !== '' ? flow_offert_mall_amne_bilagor($mallId, '', 'Hej Anna,', 'Anna') : null;
    if ($mall === null || $mall['bilagor'] === null) {
        return $pack;
    }
    // Fynd 29: samma mallbilagor som utskicket. Standard-PDF och teambild byts mot mallens aktiva filer.
    $kvar = [];
    foreach ((array) ($pack['atts'] ?? []) as $att) {
        $kind = (string) ($att['ref']['kind'] ?? '');
        if (!in_array($kind, ['quote_pdf', 'notis_pdf', 'team_image'], true)) {
            $kvar[] = $att;
        }
    }
    $atts = array_merge($mall['bilagor'], $kvar);
    $cids = array_column($mall['bilagor'], 'content_id');
    if (!in_array('team', $cids, true) && !in_array('team-hq-energi.jpg', $cids, true)) {
        $pack['body'] = (string) preg_replace('/<img\b[^>]*src="cid:(?:team|team-hq-energi\.jpg)"[^>]*>/i', '', (string) ($pack['body'] ?? ''));
    }
    $pack['atts'] = $atts;
    $pack['files'] = array_values(array_unique(array_map(static fn (array $a): string => (string) ($a['filename'] ?? ''), $atts)));
    $pack['pdf'] = $mall['pdf'] ? 1 : 0;
    if (!$mall['pdf']) {
        $pack['why'] = 'offert-PDF saknas för ' . (string) ($pack['label'] ?? $offer);
    } elseif ((int) $pack['template'] === 1) {
        $pack['why'] = '';
    }

    return $pack;
}

/**
 * @param array<string, mixed> $set
 * @return array{template:int,pdf:int,files:list<string>,body:string,why:string}
 */
function flow_inkorg_quote_test_pack_bas(string $key, string $company, string $offer, array $set, string $variant = ''): array
{
    $label = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri'][$offer] ?? $offer;
    $files = [];
    $why = '';
    $body = '';
    $template = 1;
    $withImage = false;
    if (in_array($offer, ['sol', 'batteri'], true) && function_exists('flow_notiser_quote_material')) {
        $mat = flow_notiser_quote_material($offer, $company, $variant);
        if (empty($mat['ok'])) {
            return [
                'template' => 0,
                'pdf' => 0,
                'files' => [],
                'body' => '',
                'why' => (string) ($mat['error'] ?? 'notisen saknas'),
                'atts' => [],
            ];
        }
        $custom = (string) $mat['body'];
        $hello = 'Hej,';
        $text = preg_match('/^Hej\b/u', $custom) === 1
            ? (string) preg_replace('/^Hej[^\n]*/u', $hello, $custom, 1)
            : $hello . "\n\n" . $custom;
        $withImage = $offer !== 'sol' && $company !== 'branch' && flow_auto_team_image_ok($company);
        $body = flow_auto_quote_html(flow_auto_text_fix($text), $company, [], $withImage, ['hs_batteri' => $key === 'batteri_hq']);
        $teamBytes = '';
        $teamName = '';
        if ($withImage) {
            $teamName = $key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team.jpg';
            $teamPath = flow_auto_team_image_path($company);
            $teamBytes = is_file($teamPath) ? (string) file_get_contents($teamPath) : '';
            if ($teamBytes !== '') {
                $files[] = $teamName;
            }
        }
        $pdfName = (string) $mat['pdf_name'];
        $pdfBytes = (string) $mat['pdf_bytes'];
        array_unshift($files, $pdfName);
        $atts = [['filename' => $pdfName, 'content_type' => 'application/pdf', 'content' => $pdfBytes, 'ref' => ['kind' => 'notis_pdf', 'key' => (string) $mat['pdf_key']]]];
        if ($teamBytes !== '' && $teamName !== '') {
            $atts[] = [
                'filename' => $teamName,
                'content_type' => 'image/jpeg',
                'content' => $teamBytes,
                'content_id' => $teamName === 'team.jpg' ? 'team' : $teamName,
                'ref' => ['kind' => 'team_image', 'company' => $company],
            ];
        }
        if ($offer === 'sol' && in_array($company, ['hq', 'branch'], true)) {
            [$body, $atts] = flow_auto_sol_photos($body, $atts, $company);
            if (flow_auto_sol_hq_has_team_cid($body) && !in_array('team.jpg', $files, true)) {
                $files[] = 'team.jpg';
            }
        }

        return ['template' => 1, 'pdf' => 1, 'files' => $files, 'body' => $body, 'why' => '', 'atts' => $atts];
    }
    if ($offer === 'sol' && in_array($company, ['hq', 'branch'], true) && ($variant === 'kopt' || $variant === 'eget')) {
        $custom = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-' . $company . '-' . $variant) : '';
        if ($custom !== '') {
            $hello = 'Hej,';
            $text = preg_match('/^Hej\b/u', $custom) === 1
                ? (string) preg_replace('/^Hej[^\n]*/u', $hello, $custom, 1)
                : $hello . "\n\n" . $custom;
            $body = flow_auto_quote_html($text, $company, [], false);
        } else {
            $body = flow_offert_mall_body($variant, 'Hej,', $company);
        }
        if (trim(strip_tags($body)) === '') {
            $template = 0;
            $why = 'solmallen saknas';
        }
    } else {
        $plainId = 'offert-' . $offer . '-' . $company;
        $plain = function_exists('flow_notiser_active_body') ? flow_notiser_active_body($plainId) : '';
        $text = trim($plain !== '' ? $plain : (string) ($set['templates'][$key] ?? ''));
        if ($text === '' || flow_auto_sol_hq_placeholder($text)) {
            $template = 0;
            $why = 'ingen offertmall för ' . $label;
        } else {
            $withImage = $company !== 'branch' && flow_auto_team_image_ok($company);
            $body = flow_auto_quote_html(flow_auto_text_fix($text), $company, [], $withImage, ['hs_batteri' => $key === 'batteri_hq']);
            if ($withImage) {
                $files[] = $key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team.jpg';
            }
        }
    }
    $teamBytes = '';
    $teamName = '';
    if (!empty($withImage)) {
        $teamPath = flow_auto_team_image_path($company);
        $teamBytes = is_file($teamPath) ? (string) file_get_contents($teamPath) : '';
        $teamName = $key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team.jpg';
        if ($teamBytes === '') {
            $withImage = false;
            $files = array_values(array_filter($files, static fn (string $name): bool => $name !== $teamName));
        }
    }
    $pdfBytes = function_exists('flow_notiser_quote_pdf_bytes') ? flow_notiser_quote_pdf_bytes($key) : null;
    $pdfOk = is_string($pdfBytes) && $pdfBytes !== '';
    if (!$pdfOk) {
        $path = flow_auto_quote_pdf_file($key);
        $pdfOk = $path !== '' && is_file($path) && (int) filesize($path) > 0;
        $pdfBytes = $pdfOk ? (string) file_get_contents($path) : '';
    }
    if ($pdfOk) {
        array_unshift($files, flow_auto_pdf_name($key));
    } elseif ($why === '') {
        $why = 'offert-PDF saknas för ' . $label;
    }
    $atts = [];
    if ($pdfOk && is_string($pdfBytes) && $pdfBytes !== '') {
        $atts[] = ['filename' => flow_auto_pdf_name($key), 'content_type' => 'application/pdf', 'content' => $pdfBytes, 'ref' => ['kind' => 'quote_pdf', 'key' => $key]];
    }
    if ($teamBytes !== '' && $teamName !== '') {
        $atts[] = [
            'filename' => $teamName,
            'content_type' => 'image/jpeg',
            'content' => $teamBytes,
            'content_id' => $teamName === 'team.jpg' ? 'team' : $teamName,
            'ref' => ['kind' => 'team_image', 'company' => $company],
        ];
    }
    if ($offer === 'sol' && in_array($company, ['hq', 'branch'], true)) {
        [$body, $atts] = flow_auto_sol_photos($body, $atts, $company);
        if (flow_auto_sol_hq_has_team_cid($body) && !in_array('team.jpg', $files, true)) {
            $files[] = 'team.jpg';
        }
    }

    return ['template' => $template, 'pdf' => $pdfOk ? 1 : 0, 'files' => $files, 'body' => $body, 'why' => $why, 'atts' => $atts];
}

/**
 * inbox.quote_test. dry=1 är standard. Visar mallar och bilagor.
 * dry=0 skickar bara till testmottagaren (flow_test_recipient), utan ärende och utan påminnelse.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_quote_test(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $to = mb_strtolower(trim((string) ($in['to'] ?? '')));
    $allowed = flow_inkorg_quote_test_allow($to);
    $set = flow_auto_settings();
    $catalog = function_exists('flow_offert_mall_katalog') ? flow_offert_mall_katalog() : [
        ['id' => 'sol_kopt', 'name' => 'Sol köpt lead', 'key' => 'sol_hq', 'offer' => 'sol', 'company' => 'hq', 'variant' => 'kopt', 'subject' => 'Solceller med batteri'],
        ['id' => 'sol_eget', 'name' => 'Sol eget lead', 'key' => 'sol_hq', 'offer' => 'sol', 'company' => 'hq', 'variant' => 'eget', 'subject' => 'Solceller med batteri'],
        ['id' => 'batteri_hq', 'name' => 'Batteri', 'key' => 'batteri_hq', 'offer' => 'batteri', 'company' => 'hq', 'variant' => '', 'subject' => 'Offert batteri'],
        ['id' => 'laddbox_hq', 'name' => 'Elbilsladdare', 'key' => 'laddbox_hq', 'offer' => 'laddbox', 'company' => 'hq', 'variant' => '', 'subject' => 'Offert Elbilsladdare'],
        ['id' => 'batteri_branch', 'name' => 'Batteri Filial', 'key' => 'batteri_branch', 'offer' => 'batteri', 'company' => 'branch', 'variant' => '', 'subject' => 'Offert batteri'],
        ['id' => 'laddbox_branch', 'name' => 'Elbilsladdare Filial', 'key' => 'laddbox_branch', 'offer' => 'laddbox', 'company' => 'branch', 'variant' => '', 'subject' => 'Offert Elbilsladdare'],
    ];
    // Utskick 29b: `mall` (mall-id) begränsar testet till en enda mall. Tomt = alla kompletta mallar som förut.
    $only = trim((string) ($in['mall'] ?? ''));
    if ($only !== '' && !in_array($only, array_column($catalog, 'id'), true)) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'allowed' => $allowed ? 1 : 0, 'error' => 'okänd mall', 'sent' => 0, 'would_send' => false, 'rows' => []];
    }
    $rows = [];
    $sent = 0;
    foreach ($catalog as $item) {
        if ($only !== '' && (string) $item['id'] !== $only) {
            continue;
        }
        $pack = flow_inkorg_quote_test_pack((string) $item['key'], (string) $item['company'], (string) $item['offer'], $set, (string) $item['variant']);
        $mallAmne = flow_offert_mall_amne_bilagor((string) $item['id'], (string) $item['subject'], 'Hej Anna,', 'Anna');
        $subject = '[TEST] ' . $mallAmne['subject'];
        $ready = (int) $pack['template'] === 1 && (int) $pack['pdf'] === 1;
        $row = [
            'id' => (string) $item['id'],
            'name' => (string) $item['name'],
            'mall' => (string) $item['variant'] === 'kopt' ? 'A' : ((string) $item['variant'] === 'eget' ? 'B' : ''),
            'subject' => $subject,
            'amne' => $mallAmne['subject'],
            'files' => $pack['files'],
            'template' => (int) $pack['template'],
            'pdf' => (int) $pack['pdf'],
            'missing' => $ready ? '' : (string) $pack['why'],
            'would_send' => false,
            'sent' => 0,
        ];
        if (!$ready) {
            $row['action'] = 'missing';
            $rows[] = $row;
            continue;
        }
        if ($to !== '' && !$allowed) {
            $row['action'] = 'refused';
            $row['missing'] = 'mottagaren måste vara testmottagaren (' . (flow_test_recipient(null) ?: 'ingen finns') . ')';
            $rows[] = $row;
            continue;
        }
        if (!$dry && !$allowed) {
            $row['action'] = 'refused';
            $rows[] = $row;
            continue;
        }
        if ($dry) {
            $row['action'] = 'would_send';
            $row['would_send'] = true;
            $rows[] = $row;
            continue;
        }
        $person = function_exists('flow_gp_owner_email') ? flow_gp_owner_email((string) $item['offer'], (string) $item['company']) : '';
        $sentRow = flow_outbound_graph_send((string) $item['company'], $to, $subject, (string) $pack['body'], true, (array) $pack['atts'], [], [
            'person_email' => $person,
            'from_name' => function_exists('flow_auto_from_name') ? flow_auto_from_name((string) $item['offer'], (string) $item['company']) : '',
        ]);
        if (!empty($sentRow['ok'])) {
            $row['action'] = 'sent';
            $row['sent'] = 1;
            $sent++;
            if (function_exists('flow_notiser_record_send') && function_exists('flow_notiser_quote_notice_id')) {
                $testId = flow_notiser_quote_notice_id(
                    (string) $item['offer'],
                    (string) $item['company'],
                    (string) $item['variant'],
                    (string) $item['variant'] === 'kopt' || (string) $item['variant'] === 'eget'
                );
                flow_notiser_record_send($testId, true, true, '');
            }
        } else {
            $row['action'] = 'hold';
            $row['missing'] = flow_auto_mask_text((string) ($sentRow['error'] ?? 'utskicket misslyckades'));
        }
        $rows[] = $row;
    }
    $would = false;
    foreach ($rows as $row) {
        if (!empty($row['would_send'])) {
            $would = true;
        }
    }

    return [
        'ok' => $dry || $allowed,
        'dry' => $dry ? 1 : 0,
        'allowed' => $allowed ? 1 : 0,
        'error' => (!$dry && !$allowed) ? 'mottagaren måste vara testmottagaren (' . (flow_test_recipient(null) ?: 'ingen finns') . ')' : '',
        'sent' => $sent,
        'would_send' => $would,
        'rows' => $rows,
    ];
}
