<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/ses_inbound.php';

/**
 * Nedladdning av bilaga på SES-mejl (docs/ses-inbound.md). Anropas av flow_inkorg_attachment_send efter inloggnings-,
 * behörighets- och trådkontroll. Råmejlets S3-nyckel slås upp per inloggad kund (ses_inbound_raw), råmejlet hämtas ur S3
 * och bara den begärda delen avkodas. Alltid Content-Disposition: attachment. Bilagan sparas sedan i kundens S3 (bilaga_s3.php).
 *
 * @param array<string, mixed> $msg meddelanderaden (redan hämtad tenant-scopat med flow_inkorg_get)
 * @param array<string, mixed> $att bilagans sparade metadata
 * @param int $index bilagans plats i $msg['attachments']
 */
function flow_inkorg_attachment_send_ses(array $msg, array $att, int $index): void
{
    $none = static fn () => flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");
    if ((string) ($msg['source'] ?? '') !== 'ses') {
        $none();

        return;
    }
    try {
        $key = flow_ses_inbound_repo()->rawKey(flow_tenant_id(), (string) (($msg['merged_src'] ?? '') !== '' ? $msg['merged_src'] : ($msg['id'] ?? ''))); // kunden är den inloggade, aldrig från request
    } catch (Throwable) {
        $key = ''; // tabellen saknas eller databasfel: ingen referens, alltså 404 (aldrig 500)
    }
    if ($key === '') {
        $none();

        return;
    }
    $cfg = flow_ses_inbound_config();
    if ($cfg === []) {
        flow_inkorg_attachment_miss('ses-konfiguration saknas');

        return;
    }
    if (!flow_ses_inbound_key_ok($cfg, $key)) {
        flow_inkorg_attachment_log('ogiltig S3-nyckel avvisad');
        $none();

        return;
    }
    $max = flow_inkorg_attachment_max_bytes();
    $got = flow_ses_inbound_s3_get($cfg, $key);
    if (!empty($got['too_big']) || strlen((string) ($got['body'] ?? '')) > $max) {
        flow_inkorg_attachment_too_big();

        return;
    }
    if ((int) ($got['code'] ?? 0) !== 200) {
        flow_inkorg_attachment_miss('s3 ' . (int) ($got['code'] ?? 0));

        return;
    }
    $part = flow_ses_mime_attachment((string) $got['body'], (int) $att['ses_part']);
    if ($part === null) {
        $none();

        return;
    }
    flow_inkorg_attachment_emit($part['bytes'], (string) ($att['mime'] ?? ''), (string) ($att['name'] ?? ''), true);
    flow_inkorg_s3_fill($msg, $index, $part['bytes']);
}

/**
 * Bilagans bytes på ett SES-mejl, för vidarebefordran (samma kontroller som flow_inkorg_attachment_send_ses men returnerar
 * innehållet i minnet i stället för att skriva ut det). null = kan inte hämtas. Inget sparas.
 *
 * shortcut: kopia av S3-hämtningen i flow_inkorg_attachment_send_ses, slå ihop de två vid nästa städning.
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $att
 */
function flow_inkorg_attachment_ses_bytes(array $msg, array $att): ?string
{
    if ((string) ($msg['source'] ?? '') !== 'ses' || !isset($att['ses_part'])) {
        return null;
    }
    try {
        $key = flow_ses_inbound_repo()->rawKey(flow_tenant_id(), (string) (($msg['merged_src'] ?? '') !== '' ? $msg['merged_src'] : ($msg['id'] ?? ''))); // kunden är den inloggade, aldrig från request
    } catch (Throwable) {
        return null;
    }
    $cfg = flow_ses_inbound_config();
    if ($key === '' || $cfg === [] || !flow_ses_inbound_key_ok($cfg, $key)) {
        return null;
    }
    $max = flow_inkorg_attachment_max_bytes();
    $got = flow_ses_inbound_s3_get($cfg, $key);
    if (!empty($got['too_big']) || strlen((string) ($got['body'] ?? '')) > $max || (int) ($got['code'] ?? 0) !== 200) {
        return null;
    }
    $part = flow_ses_mime_attachment((string) $got['body'], (int) $att['ses_part']);

    return $part === null ? null : (string) $part['bytes'];
}
