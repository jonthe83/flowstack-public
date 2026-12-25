<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Bilagor som referens i köernas job (mail_queue och send_queue).
 * Inga filer sparas hos oss: kön lagrar filnamn, typ, content_id och en referens.
 * Bytes byggs om precis före sändning med samma funktioner som den direkta sändningen.
 *
 * strip: bilaga med bytes blir metadata + ref. Utan byggbar ref blir den {kind: missing}.
 * rebuild: bilaga med ref men utan bytes blir bilaga med bytes. Bilaga med bytes lämnas orörd
 * (gamla rader). Bilaga utan bytes och utan ref lämnas orörd (hanteraren hoppar över den som förut).
 * graph_attachment: bilaga i ett befintligt meddelande i bolagets brevlåda ({company, message_id, attachment_id}).
 * Brevlådan slås upp vid sändning för den kund som körs; ingen adress sparas i referensen.
 * send_guard* rörs inte: referensen skapas av hanterarna före spärren, återuppbyggnaden sker i hanterarna.
 */

const FLOW_MAIL_ATT_KINDS = ['quote_pdf', 'notis_pdf', 'team_image', 'sol_hq_team', 'lead_pdf', 'seom_pdf', 'solkampanj_pdf', 'graph_attachment', 'offert_mall_fil'];
const FLOW_MAIL_ATT_BYTE_KEYS = ['content', 'data', 'contentBytes', 'content_base64', 'bytes'];

/** @param array<string,mixed> $a */
function flow_mail_att_has_bytes(array $a): bool
{
    foreach (FLOW_MAIL_ATT_BYTE_KEYS as $k) {
        if (isset($a[$k]) && is_string($a[$k]) && $a[$k] !== '') {
            return true;
        }
    }

    return false;
}

/** @param array<string,mixed> $a */
function flow_mail_att_name(array $a): string
{
    return trim((string) ($a['filename'] ?? $a['fileName'] ?? $a['file_name'] ?? '')) ?: 'bilaga';
}

function flow_mail_att_tenant(): int
{
    return function_exists('flow_tenant_param') ? flow_tenant_param() : 1;
}

/**
 * Bilagor till referenser. Inga byte-nycklar finns kvar i resultatet.
 * @param array<int|string,mixed> $atts
 * @return list<array<string,mixed>>
 */
function flow_mail_att_strip(array $atts): array
{
    $out = [];
    foreach ($atts as $a) {
        if (!is_array($a)) {
            continue;
        }
        $hadBytes = flow_mail_att_has_bytes($a);
        $row = array_diff_key($a, array_flip(FLOW_MAIL_ATT_BYTE_KEYS));
        $ref = $a['ref'] ?? null;
        if (is_array($ref) && in_array((string) ($ref['kind'] ?? ''), FLOW_MAIL_ATT_KINDS, true)) {
            $row['ref'] = $ref + ['tenant' => flow_mail_att_tenant()];
        } elseif ($hadBytes) {
            $row['ref'] = ['kind' => 'missing'];
        } else {
            unset($row['ref']);
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * Som strip, men bara bilagor med känd referenstyp strippas. Övriga (utan ref) lämnas orörda med sina bytes,
 * så att ett mejl utan byggbar ref inte börjar misslyckas. Används av «blocked»-köningen.
 * @param array<int|string,mixed> $atts
 * @return array<int|string,mixed>
 */
function flow_mail_att_strip_known(array $atts): array
{
    foreach ($atts as $i => $a) {
        $ref = is_array($a) ? ($a['ref'] ?? null) : null;
        if (is_array($ref) && in_array((string) ($ref['kind'] ?? ''), FLOW_MAIL_ATT_KINDS, true)) {
            $atts[$i] = flow_mail_att_strip([$a])[0];
        }
    }

    return $atts;
}

/**
 * SEOM-föranmälan ritas deterministiskt ur ordern. Bara samma bytes som vid direkt sändning (hash), annars ''.
 * @param array<string,mixed> $ref
 */
function flow_mail_att_seom_bytes(array $ref): string
{
    $fns = ['flow_purchase_get', 'flow_seom_fullmakt_applies', 'flow_seom_require_anlaggnings_id', 'flow_seom_fullmakt_fields', 'flow_seom_fullmakt_pdf'];
    foreach ($fns as $fn) {
        if (!function_exists($fn)) {
            return '';
        }
    }
    $orderId = (int) ($ref['order_id'] ?? 0);
    $want = (string) ($ref['sha256'] ?? '');
    if ($orderId <= 0 || $want === '') {
        return '';
    }
    try {
        $row = flow_purchase_get($orderId);
        if (!is_array($row) || !flow_seom_fullmakt_applies($row)) {
            return '';
        }
        $row['anlaggnings_id'] = flow_seom_require_anlaggnings_id($row);
        $bytes = flow_seom_fullmakt_pdf(flow_seom_fullmakt_fields($row));
    } catch (Throwable) {
        return '';
    }

    return $bytes !== '' && hash_equals($want, flow_mail_att_seom_hash($bytes)) ? $bytes : '';
}

/** PDF:en stämplar CreationDate med ritningstiden; hashen ser bort från den så resten (innehållet) jämförs. */
function flow_mail_att_seom_hash(string $pdf): string
{
    return hash('sha256', (string) preg_replace('/\/CreationDate \([^)]*\)/', '', $pdf));
}

/**
 * Solkampanjens broschyr/batteri-PDF. Läses med producentens funktion (sökvägen aldrig ur jobbet).
 * Bara samma bytes som när mejlet köades (hash), annars ''. Funktionerna finns bara för Flow.
 * @param array<string,mixed> $ref
 */
function flow_mail_att_solkampanj_bytes(array $ref): string
{
    $fn = match ((string) ($ref['which'] ?? '')) {
        'brochure' => 'flow_solkampanj_brochure_attachment',
        'battery' => 'flow_solkampanj_battery_attachment',
        default => '',
    };
    $want = (string) ($ref['sha256'] ?? '');
    if ($fn === '' || $want === '' || !function_exists($fn)) {
        return '';
    }
    try {
        $att = $fn();
    } catch (Throwable) {
        return '';
    }
    $bytes = is_array($att) ? (string) ($att['content'] ?? '') : '';

    return $bytes !== '' && hash_equals($want, hash('sha256', $bytes)) ? $bytes : '';
}

/**
 * Bilaga från ett meddelande i bolagets brevlåda (Graph). '' när något saknas, hämtningen misslyckas eller storleken inte stämmer.
 * @param array<string,mixed> $ref
 */
function flow_mail_att_graph_bytes(array $ref): string
{
    $company = (string) ($ref['company'] ?? '');
    $mid = (string) ($ref['message_id'] ?? '');
    $aid = (string) ($ref['attachment_id'] ?? '');
    if ($company === '' || $mid === '' || $aid === '' || !function_exists('flow_graph_mailboxes')) {
        return '';
    }
    $box = (string) (flow_graph_mailboxes()[$company] ?? '');
    if ($box === '') {
        return '';
    }
    require_once dirname(__DIR__) . '/inkorg_attachment.php';
    $r = flow_inkorg_graph_attachment_fetch($box, $mid, $aid, 0);
    $bytes = !empty($r['ok']) && is_string($r['bytes'] ?? null) ? $r['bytes'] : '';
    $size = (int) ($ref['size'] ?? 0);

    return $bytes !== '' && ($size <= 0 || strlen($bytes) === $size) ? $bytes : '';
}

/** Bytes för en referens, eller '' när den inte går att bygga om. @param array<string,mixed> $ref */
function flow_mail_att_ref_bytes(array $ref): string
{
    $kind = (string) ($ref['kind'] ?? '');
    if (!in_array($kind, FLOW_MAIL_ATT_KINDS, true)) {
        return '';
    }
    if ((int) ($ref['tenant'] ?? 0) !== flow_mail_att_tenant()) {
        return '';
    }
    $key = (string) ($ref['key'] ?? '');
    $keyOk = $key !== '' && function_exists('flow_auto_asset_keys') && in_array($key, flow_auto_asset_keys(), true);
    if ($kind === 'quote_pdf') {
        if (!$keyOk || !function_exists('flow_auto_quote_pdf_file')) {
            return '';
        }
        // Samma ordning som direkta sändningen: Notiser först, annars filen.
        $bytes = function_exists('flow_notiser_quote_pdf_bytes') ? flow_notiser_quote_pdf_bytes($key) : null;
        if (is_string($bytes) && $bytes !== '') {
            return $bytes;
        }
        $path = flow_auto_quote_pdf_file($key);
        $file = $path !== '' && is_file($path) ? file_get_contents($path) : false;

        return is_string($file) ? $file : '';
    }
    if ($kind === 'notis_pdf') {
        if (!$keyOk || !function_exists('flow_notiser_quote_pdf_load')) {
            return '';
        }

        return (string) (flow_notiser_quote_pdf_load($key)['bytes'] ?? '');
    }
    if ($kind === 'team_image') {
        $company = (string) ($ref['company'] ?? '');
        if (!in_array($company, ['hq', 'branch'], true) || !function_exists('flow_auto_team_image_ok') || !flow_auto_team_image_ok($company)) {
            return '';
        }
        $file = file_get_contents(flow_auto_team_image_path($company));

        return is_string($file) ? $file : '';
    }
    if ($kind === 'sol_hq_team') {
        return function_exists('flow_auto_sol_hq_team_bytes') ? flow_auto_sol_hq_team_bytes() : '';
    }
    if ($kind === 'seom_pdf') {
        return flow_mail_att_seom_bytes($ref);
    }
    if ($kind === 'solkampanj_pdf') {
        return flow_mail_att_solkampanj_bytes($ref);
    }
    if ($kind === 'graph_attachment') {
        return flow_mail_att_graph_bytes($ref);
    }
    if ($kind === 'offert_mall_fil') {
        if (!function_exists('flow_offert_mall_fil_ref_bytes')) {
            require_once dirname(__DIR__) . '/offert_mall_redigera.php';
        }

        return flow_offert_mall_fil_ref_bytes($ref);
    }
    // lead_pdf
    $name = basename((string) ($ref['name'] ?? ''));
    if ($name === '' || !function_exists('flow_lead_pdf_file')) {
        return '';
    }
    $path = flow_lead_pdf_file($name);
    $file = $path !== '' && is_file($path) ? file_get_contents($path) : false;

    return is_string($file) ? $file : '';
}

/**
 * @param array<int|string,mixed> $atts
 * @return array{ok:bool, atts:array<int|string,mixed>, file:string}
 */
function flow_mail_att_rebuild(array $atts): array
{
    foreach ($atts as $i => $a) {
        if (!is_array($a) || flow_mail_att_has_bytes($a) || !is_array($a['ref'] ?? null)) {
            continue;
        }
        $bytes = flow_mail_att_ref_bytes($a['ref']);
        if ($bytes === '') {
            return ['ok' => false, 'atts' => $atts, 'file' => flow_mail_att_name($a)];
        }
        $a['content'] = $bytes;
        $a['data'] = base64_encode($bytes);
        $atts[$i] = $a;
    }

    return ['ok' => true, 'atts' => $atts, 'file' => ''];
}

/** Var bilagorna ligger i ett jobbs args. */
function flow_mail_att_job_path(string $handler): ?string
{
    return match ($handler) {
        'system_mail', 'graph_reply', 'graph_send' => 'opts',
        'outbound', 'gp_send', 'email_hs' => '',
        default => null,
    };
}

/** @param array<string,mixed> $args @return array<string,mixed> */
function flow_mail_att_strip_job(string $handler, array $args): array
{
    $where = flow_mail_att_job_path($handler);
    if ($where === null) {
        return $args;
    }
    if ($where === 'opts') {
        if (is_array($args['opts']['attachments'] ?? null)) {
            $args['opts']['attachments'] = flow_mail_att_strip($args['opts']['attachments']);
        }
    } elseif (is_array($args['attachments'] ?? null)) {
        $args['attachments'] = flow_mail_att_strip($args['attachments']);
    }

    return $args;
}

/**
 * @param array<string,mixed> $args
 * @return array{ok:bool, args:array<string,mixed>, file:string}
 */
function flow_mail_att_rebuild_job(string $handler, array $args): array
{
    $where = flow_mail_att_job_path($handler);
    $atts = $where === 'opts' ? ($args['opts']['attachments'] ?? null) : ($where === '' ? ($args['attachments'] ?? null) : null);
    if (!is_array($atts)) {
        return ['ok' => true, 'args' => $args, 'file' => ''];
    }
    $r = flow_mail_att_rebuild($atts);
    if ($r['ok']) {
        if ($where === 'opts') {
            $args['opts']['attachments'] = $r['atts'];
        } else {
            $args['attachments'] = $r['atts'];
        }
    }

    return ['ok' => $r['ok'], 'args' => $args, 'file' => $r['file']];
}

/** Filnamnet på första bilagan som aldrig kan byggas om (kind missing), annars ''. @param array<string,mixed> $args */
function flow_mail_att_job_missing(string $handler, array $args): string
{
    $where = flow_mail_att_job_path($handler);
    $atts = $where === 'opts' ? ($args['opts']['attachments'] ?? null) : ($where === '' ? ($args['attachments'] ?? null) : null);
    foreach (is_array($atts) ? $atts : [] as $a) {
        if (is_array($a) && flow_mail_att_has_bytes($a) && !is_array($a['ref'] ?? null)) {
            return flow_mail_att_name($a);
        }
        if (is_array($a) && is_array($a['ref'] ?? null) && (string) ($a['ref']['kind'] ?? '') === 'missing') {
            return flow_mail_att_name($a);
        }
    }

    return '';
}
