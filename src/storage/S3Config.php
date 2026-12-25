<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Ett användningsområde = en bucket. Konstanten är nyckeln i konfigfilen. Backuper är bara förberedda, ingen kod skriver dit än. */
const FLOW_S3_ATTACHMENTS = 'bucket_attachments';
const FLOW_S3_BACKUPS = 'bucket_backups';

/**
 * Hetzner Object Storage ur data/.private/secrets/hetzner-s3.json (0600, läggs dit för hand av Jonathan; mall
 * config/hetzner-s3.json.example, se docs/hetzner-s3.md). Saknas filen, är den oläsbar eller innehåller platshållare är S3 av.
 * Endpoint måste vara exakt https://<region>.your-objectstorage.com, så att nycklarna aldrig signerar mot en annan värd.
 * Värdena returneras bara till anroparen; de skrivs aldrig i fel, logg eller HTML.
 *
 * @return array{endpoint:string, region:string, bucket_attachments:string, bucket_backups:string, access_key:string, secret_key:string}|array{}
 */
function flow_s3_config(): array
{
    $path = flow_data_dir() . '/secrets/hetzner-s3.json';
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $j = json_decode((string) file_get_contents($path), true);
    if (!is_array($j)) {
        return [];
    }
    $out = [];
    foreach (['endpoint', 'region', FLOW_S3_ATTACHMENTS, FLOW_S3_BACKUPS, 'access_key', 'secret_key'] as $k) {
        $v = $j[$k] ?? null;
        if (!is_string($v) || $v === '' || strlen($v) > 300 || preg_match('/[\s\x00-\x1f\x7f]/', $v) === 1 || str_starts_with($v, 'DIN_')) {
            return [];
        }
        $out[$k] = $v;
    }
    $out['endpoint'] = rtrim($out['endpoint'], '/');
    $bucket = '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D';
    $ok = preg_match('/^[a-z]{3,4}\d{1,2}$/D', $out['region']) === 1
        && $out['endpoint'] === 'https://' . $out['region'] . '.your-objectstorage.com'
        && preg_match($bucket, $out[FLOW_S3_ATTACHMENTS]) === 1
        && preg_match($bucket, $out[FLOW_S3_BACKUPS]) === 1
        && $out[FLOW_S3_ATTACHMENTS] !== $out[FLOW_S3_BACKUPS];

    return $ok ? $out : [];
}
