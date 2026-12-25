<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/esign (E-signering). Läser och skriver bara via e-signeringens core-funktioner (flow_esign_docs, flow_esign_find,
 * flow_esign_create_draft, flow_esign_template_start, flow_esign_save_signers, flow_esign_try_send), som filtrerar på nyckelns kund.
 * Kunden kommer alltid ur nyckeln. Id i URL:en är dokumentets publika id (24 hex, hash av token), aldrig token.
 *
 * SÄKERHET: svaren innehåller aldrig signeringstoken, signeringslänk, signatärens token, OTP-kod eller nonce. Den som läser API:t kan
 * alltså inte signera åt kunden. Skicka (POST /esign/{id}/send) går genom samma flöde som knappen Skicka (flow_esign_try_send:
 * sändspärr, flow_esign_deliver, testläge och mejlspärrar) och kräver ett uttryckligt {"confirm": true}.
 */

const FLOW_API_ESIGN_STATUSES = ['draft', 'sent', 'opened', 'partial', 'signed', 'declined', 'expired', 'revoked'];

function flow_api_esign_boot(): void
{
    require_once dirname(__DIR__, 2) . '/esign.php';
    require_once dirname(__DIR__, 2) . '/esign_store.php';
    require_once dirname(__DIR__, 2) . '/esign_templates.php';
    require_once dirname(__DIR__, 2) . '/esign_ui.php';
    flow_esign_boot_store();
}

/** Core-läget (svenska) → API-status. @param array<string, mixed> $doc */
function flow_api_esign_status(array $doc): string
{
    return match (flow_esign_list_status($doc)) {
        'utkast' => 'draft',
        'oppet' => 'opened',
        'delvis' => 'partial',
        'signerat' => 'signed',
        'nekat' => 'declined',
        'utganget' => 'expired',
        'aterkallat' => 'revoked',
        default => 'sent',
    };
}

/** @param array<string, mixed> $doc @return array<string, mixed> Aldrig token, länk eller kod. */
function flow_api_esign_view(array $doc, bool $withSigners = false): array
{
    $str = static fn (mixed $v): ?string => trim((string) ($v ?? '')) !== '' ? trim((string) $v) : null;
    $out = [
        'id' => flow_esign_public_id($doc),
        'title' => $str($doc['title'] ?? null),
        'status' => flow_api_esign_status($doc),
        'source_name' => $str($doc['source_name'] ?? null),
        'page_count' => (int) ($doc['page_count'] ?? 0),
        'message' => $str($doc['kundmeddelande'] ?? null),
        'created_at' => $str($doc['created_at'] ?? null),
        'sent_at' => $str($doc['sent_at'] ?? null),
        'expires_at' => $str($doc['expires_at'] ?? null),
        'signed_at' => $str($doc['signed_at'] ?? null),
    ];
    if ($withSigners) {
        $rows = flow_esign_signers((string) ($doc['token'] ?? ''));
        $signers = [];
        foreach ($rows as $s) {
            $signers[] = [
                'name' => $str($s['name'] ?? null),
                'email' => $str($s['email'] ?? null),
                'phone' => $str($s['phone'] ?? null),
                'order' => (int) ($s['order_no'] ?? 1),
                'role' => (string) ($s['role'] ?? 'signer') === 'viewer' ? 'viewer' : 'signer',
                'require_otp' => !empty($s['require_otp']),
                'status' => (string) ($s['status'] ?? 'draft'),
                'sent_at' => $str($s['sent_at'] ?? null),
                'signed_at' => $str($s['signed_at'] ?? null),
            ];
        }
        if ($signers === [] && $str($doc['epost'] ?? null) !== null) {
            $signers[] = ['name' => $str($doc['namn'] ?? null), 'email' => $str($doc['epost']), 'phone' => null, 'order' => 1, 'role' => 'signer', 'require_otp' => false, 'status' => (string) ($doc['status'] ?? 'draft'), 'sent_at' => null, 'signed_at' => null];
        }
        $out['signers'] = $signers;
    }

    return $out;
}

/** Dokumentet i nyckelns kund, annars 404. Raderade och andra dokumenttyper räknas som saknade. @return array<string, mixed> */
function flow_api_esign_load(string $id): array
{
    flow_api_esign_boot();
    $found = preg_match('/\A[a-f0-9]{24}\z/', $id) === 1 ? flow_esign_find($id) : null; // tenant-filtrerad
    if ($found === null) {
        throw flow_api_not_found('E-signeringen');
    }
    $doc = $found[1];
    $doc['token'] = $found[0];
    if (!flow_esign_is_esign_doc($doc) || flow_esign_is_deleted($doc) || flow_esign_doc_is_test($doc)) {
        throw flow_api_not_found('E-signeringen');
    }

    return $doc;
}

/**
 * Signatärerna ur kroppen: lista av {name, email, phone, order, role, require_otp}. Fel läggs i $err.
 *
 * @param array<string, mixed> $body
 * @param list<array{field: string, message: string}> $err
 * @return list<array<string, mixed>>|null
 */
function flow_api_esign_body_signers(array $body, array &$err): ?array
{
    if (!array_key_exists('signers', $body)) {
        return null;
    }
    $raw = $body['signers'];
    if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 10) {
        $err[] = ['field' => 'signers', 'message' => 'Lista med 1 till 10 signatärer.'];

        return null;
    }
    $out = [];
    foreach ($raw as $i => $s) {
        $p = 'signers.' . $i;
        if (!is_array($s) || array_is_list($s) && $s !== []) {
            $err[] = ['field' => $p, 'message' => 'Måste vara ett objekt.'];
            continue;
        }
        foreach (flow_api_unknown_fields($s, ['name', 'email', 'phone', 'order', 'role', 'require_otp'], $p . '.') as $e) {
            $err[] = $e;
        }
        $local = [];
        $name = flow_api_body_str($s, 'name', 120, $local);
        $email = flow_api_body_str($s, 'email', 120, $local);
        $phone = flow_api_body_str($s, 'phone', 40, $local);
        foreach ($local as $e) {
            $err[] = ['field' => $p . '.' . $e['field'], 'message' => $e['message']];
        }
        if ($email === null || $email === '' || flow_esign_validate_email($email) !== '') {
            $err[] = ['field' => $p . '.email', 'message' => 'Giltig e-postadress krävs.'];
        }
        $role = $s['role'] ?? 'signer';
        if (!in_array($role, ['signer', 'viewer'], true)) {
            $err[] = ['field' => $p . '.role', 'message' => 'signer eller viewer.'];
        }
        $order = $s['order'] ?? ($i + 1);
        if (!is_int($order) || $order < 1 || $order > 50) {
            $err[] = ['field' => $p . '.order', 'message' => 'Heltal 1–50.'];
        }
        $otp = $s['require_otp'] ?? false;
        if (!is_bool($otp)) {
            $err[] = ['field' => $p . '.require_otp', 'message' => 'true eller false.'];
        } elseif ($otp && ($phone === null || $phone === '')) {
            $err[] = ['field' => $p . '.phone', 'message' => 'Telefon krävs när require_otp är true.'];
        }
        $out[] = ['name' => (string) $name, 'email' => (string) $email, 'phone' => (string) $phone, 'order' => $order, 'role' => $role, 'require_otp' => $otp === true];
    }

    return $out;
}

/**
 * Sparar signatärerna på ett utkast. Utan placerade fält ersätts raderna via core (flow_esign_save_signers). Har utkastet fält
 * (från en mall) får raderna bara fyllas i på plats, så att fälten behåller sina signatärer.
 *
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 */
function flow_api_esign_apply_signers(array $doc, array $signers): void
{
    $token = (string) $doc['token'];
    if (flow_esign_fields($token) !== []) {
        $rows = flow_esign_signers($token);
        if (count($rows) !== count($signers)) {
            throw flow_api_invalid([['field' => 'signers', 'message' => 'Utkastet har placerade fält för ' . count($rows) . ' signatärer: skicka lika många.']]);
        }
        foreach ($rows as $i => $row) {
            flow_esign_signer_update((int) $row['id'], ['name' => $signers[$i]['name'], 'email' => $signers[$i]['email'], 'phone' => $signers[$i]['phone']]);
        }
        flow_esign_signer_contacts_release($token, $rows);
        $doc['namn'] = $doc['invite_namn'] = $signers[0]['name'];
        $doc['epost'] = $doc['invite_epost'] = $signers[0]['email'];
        fullmakt_save_pending($doc);

        return;
    }
    $post = ['signer_name' => [], 'signer_email' => [], 'signer_phone' => [], 'signer_order' => [], 'signer_role' => [], 'signer_otp' => []];
    foreach ($signers as $s) {
        $post['signer_name'][] = $s['name'];
        $post['signer_email'][] = $s['email'];
        $post['signer_phone'][] = $s['phone'];
        $post['signer_order'][] = $s['order'];
        $post['signer_role'][] = $s['role'];
        $post['signer_otp'][] = $s['require_otp'] ? '1' : '0';
    }
    $code = flow_esign_save_signers($doc, $post);
    if ($code !== 'sparat') {
        throw flow_api_invalid([['field' => 'signers', 'message' => 'Signatärerna kunde inte sparas (' . $code . ').']]);
    }
}

flow_api_register('GET', '/esign', static function (array $ctx, array $params, array $req): array {
    flow_api_esign_boot();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $status = flow_api_query_str($q, 'status', 12);
    if ($status !== '' && !in_array($status, FLOW_API_ESIGN_STATUSES, true)) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'En av: ' . implode(', ', FLOW_API_ESIGN_STATUSES) . '.']]);
    }
    $text = flow_api_query_str($q, 'q', 100);
    $match = [];
    foreach (flow_esign_docs(null, false) as $token => $doc) { // tenant-filtrerad, utan testdokument
        $doc['token'] = (string) $token;
        if (!flow_esign_is_esign_doc($doc) || flow_esign_is_deleted($doc)) {
            continue;
        }
        if ($status !== '' && flow_api_esign_status($doc) !== $status) {
            continue;
        }
        if ($text !== '' && !flow_esign_doc_matches($doc, $text)) {
            continue;
        }
        $match[] = $doc;
    }
    usort($match, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    $slice = array_slice($match, $page['offset'], $page['limit']);

    return flow_api_list_response(
        array_map(static fn (array $d): array => flow_api_esign_view($d), $slice),
        $page,
        count($match),
        count($match) > $page['offset'] + $page['limit']
    );
}, ['scope' => 'read']);

flow_api_register('GET', '/esign/templates', static function (): array {
    flow_api_esign_boot();
    $out = [];
    foreach (flow_esign_templates() as $t) { // WHERE tenant_id = nyckelns kund
        $out[] = [
            'id' => (int) $t['id'],
            'name' => (string) ($t['name'] ?? ''),
            'title' => (string) ($t['title'] ?? '') !== '' ? (string) $t['title'] : null,
            'filename' => (string) ($t['filename'] ?? '') !== '' ? (string) $t['filename'] : null,
            'created_at' => (string) ($t['created_at'] ?? '') !== '' ? (string) $t['created_at'] : null,
        ];
    }

    return flow_api_ok($out, ['count' => count($out)]);
}, ['scope' => 'read']);

flow_api_register('GET', '/esign/{id}', static function (array $ctx, array $params): array {
    return flow_api_ok(flow_api_esign_view(flow_api_esign_load(flow_api_id_param($params)), true));
}, ['scope' => 'read']);

flow_api_register('POST', '/esign', static function (array $ctx, array $params, array $req): array {
    flow_api_esign_boot();
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['pdf_base64', 'filename', 'template_id', 'title', 'message', 'signers']);
    $filename = flow_api_body_str($body, 'filename', 150, $err);
    $title = flow_api_body_str($body, 'title', 200, $err);
    $message = flow_api_body_str($body, 'message', 1000, $err);
    $signers = flow_api_esign_body_signers($body, $err);
    $hasPdf = array_key_exists('pdf_base64', $body);
    $hasTpl = array_key_exists('template_id', $body);
    if ($hasPdf === $hasTpl) {
        $err[] = ['field' => $hasPdf ? 'template_id' : 'pdf_base64', 'message' => 'Ange antingen pdf_base64 eller template_id.'];
    }
    $bytes = '';
    if ($hasPdf) {
        $b64 = $body['pdf_base64'];
        $bytes = is_string($b64) && strlen($b64) <= (int) (FLOW_ESIGN_MAX_PDF * 1.4) ? (string) base64_decode($b64, true) : '';
        $name = $filename !== null && $filename !== '' ? $filename : 'dokument.pdf';
        $code = flow_esign_validate_pdf($bytes, $name);
        if ($code !== '') {
            $err[] = ['field' => 'pdf_base64', 'message' => 'Giltig PDF i base64 krävs (högst ' . (int) (FLOW_ESIGN_MAX_PDF / 1048576) . ' MB).'];
        }
        if ($signers === null && !array_key_exists('signers', $body)) {
            $err[] = ['field' => 'signers', 'message' => 'Minst en signatär krävs.'];
        }
    }
    $tplId = $body['template_id'] ?? null;
    if ($hasTpl && (!is_int($tplId) || $tplId < 1)) {
        $err[] = ['field' => 'template_id', 'message' => 'Heltal från 1.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    if ($hasTpl) {
        $started = flow_esign_template_start((int) $tplId); // WHERE tenant_id = nyckelns kund
        $codeTpl = (string) ($started['code'] ?? 'hittades');
        if ($codeTpl === 'nekad') {
            throw new FlowApiException(403, 'forbidden', 'Mallen tillhör ett annat bolag.');
        }
        if ($codeTpl === 'pdf_trasig') {
            throw flow_api_invalid([['field' => 'template_id', 'message' => 'Mallens PDF kunde inte läsas.']]);
        }
        if ($codeTpl !== 'mallstart') {
            throw flow_api_not_found('Mallen');
        }
        $doc = flow_api_esign_load((string) $started['public']);
    } else {
        $first = $signers[0] ?? ['name' => '', 'email' => ''];
        try {
            $doc = flow_esign_create_draft($bytes, $filename !== null && $filename !== '' ? $filename : 'dokument.pdf', (string) $first['email'], (string) $first['name'], (string) $message);
        } catch (FlowEsignPdfException) {
            throw flow_api_invalid([['field' => 'pdf_base64', 'message' => 'PDF-filen kunde inte läsas.']]);
        }
        $doc['token'] = (string) $doc['token'];
    }
    $dirty = false;
    if ($title !== null && $title !== '') {
        $doc['title'] = flow_esign_clip($title, 200);
        $dirty = true;
    }
    if ($hasTpl && $message !== null && $message !== '') {
        $doc['kundmeddelande'] = flow_esign_clip($message, 1000);
        $dirty = true;
    }
    if ($dirty) {
        fullmakt_save_pending($doc);
    }
    if ($signers !== null && ($hasTpl || count($signers) > 1)) {
        flow_api_esign_apply_signers($doc, $signers);
    }
    $doc = flow_api_esign_load(flow_esign_public_id($doc));
    $res = flow_api_created(flow_api_esign_view($doc, true));
    $res['target'] = ['type' => 'esign', 'id' => flow_esign_public_id($doc)];

    return $res;
});

flow_api_register('PATCH', '/esign/{id}', static function (array $ctx, array $params, array $req): array {
    $doc = flow_api_esign_load(flow_api_id_param($params));
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['title', 'message', 'signers']);
    $title = flow_api_body_str($body, 'title', 200, $err, false);
    $message = flow_api_body_str($body, 'message', 1000, $err);
    $signers = flow_api_esign_body_signers($body, $err);
    if ($title === null && $message === null && $signers === null && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Inga fält att ändra (title, message, signers).'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    if (flow_api_esign_status($doc) !== 'draft') {
        throw new FlowApiException(409, 'conflict', 'Bara utkast kan ändras. Dokumentet är redan skickat.');
    }
    if ($title !== null || $message !== null) {
        if ($title !== null) {
            $doc['title'] = flow_esign_clip($title, 200);
        }
        if ($message !== null) {
            $doc['kundmeddelande'] = flow_esign_clip($message, 1000);
        }
        fullmakt_save_pending($doc);
    }
    if ($signers !== null) {
        flow_api_esign_apply_signers($doc, $signers);
    }
    $out = flow_api_esign_load(flow_esign_public_id($doc));
    $res = flow_api_ok(flow_api_esign_view($out, true));
    $res['target'] = ['type' => 'esign', 'id' => flow_esign_public_id($doc)];

    return $res;
});

flow_api_register('POST', '/esign/{id}/send', static function (array $ctx, array $params, array $req): array {
    $doc = flow_api_esign_load(flow_api_id_param($params));
    $body = flow_api_body($req);
    flow_api_reject_unknown($body, ['confirm']);
    if (($body['confirm'] ?? null) !== true) {
        throw flow_api_invalid([['field' => 'confirm', 'message' => 'Skicka kräver {"confirm": true}.']]);
    }
    $status = flow_api_esign_status($doc);
    if (in_array($status, ['signed', 'declined', 'revoked', 'expired'], true)) {
        throw new FlowApiException(409, 'conflict', 'Dokumentet är ' . $status . ' och kan inte skickas.');
    }
    $rows = flow_esign_signers((string) $doc['token']);
    $need = array_filter($rows, static fn (array $s): bool => (string) ($s['role'] ?? 'signer') !== 'viewer');
    $bad = $rows === [] ? [flow_esign_validate_email((string) ($doc['epost'] ?? '')) !== ''] : array_map(static fn (array $s): bool => flow_esign_validate_email((string) ($s['email'] ?? '')) !== '', $rows);
    if ($need === [] && $rows !== [] || in_array(true, $bad, true)) {
        throw flow_api_invalid([['field' => 'signers', 'message' => 'Varje signatär behöver en giltig e-postadress och minst en måste vara signer.']]);
    }
    $result = flow_esign_try_send($doc); // samma flöde som knappen Skicka
    $delivery = match ($result) {
        'skickad' => 'sent',
        'koad' => 'queued',
        'test' => 'blocked',
        default => '',
    };
    if ($delivery === '') {
        throw match ($result) {
            'nyss' => new FlowApiException(409, 'conflict', 'Inbjudan skickades nyss. Vänta en stund innan du skickar igen.'),
            'dubblett' => new FlowApiException(409, 'duplicate', 'Samma inbjudan är redan skickad.'),
            'signerad' => new FlowApiException(409, 'conflict', 'Dokumentet är redan signerat.'),
            'mejl' => new FlowApiException(502, 'mail_failed', 'Mejlet kunde inte skickas.'),
            default => new FlowApiException(500, 'server_error', 'Något gick fel.'),
        };
    }
    $out = flow_api_esign_load(flow_esign_public_id($doc));
    $res = flow_api_ok(['esign' => flow_api_esign_view($out, true), 'delivery' => $delivery]);
    $res['target'] = ['type' => 'esign', 'id' => flow_esign_public_id($doc)];

    return $res;
});
