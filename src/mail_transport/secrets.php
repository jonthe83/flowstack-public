<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/../utskick_token.php';

/**
 * Leverantörsnycklar krypteras med AES-256-GCM. Nyckeln kommer från
 * appens hemlighet (FLOW_UTSKICK_SECRET eller flow_auth_secret) via HKDF.
 * Filen ligger under data-katalogen, utanför git. Klartext loggas inte.
 */

function flow_utskick_providers_path(): string
{
    $override = $GLOBALS['_FLOW_UTSKICK_PROVIDERS_FILE'] ?? null;
    if (is_string($override) && $override !== '') {
        return $override;
    }

    return flow_data_dir() . '/secrets/utskick-providers.enc';
}

function flow_utskick_providers_key(): string
{
    if (!function_exists('hash_hkdf')) {
        return '';
    }
    $secret = flow_utskick_secret();
    if ($secret === '') {
        return '';
    }

    return hash_hkdf('sha256', $secret, 32, 'flow-utskick-providers-v1');
}

/** @return array<string, list<string>> */
function flow_utskick_secret_fields(): array
{
    return [
        'postmark' => ['server_token', 'webhook_secret'],
        'ses' => ['access_key_id', 'secret_access_key', 'session_token'],
        'sendora' => ['api_token', 'webhook_secret'],
        'mailjet' => ['api_key', 'secret_key', 'webhook_user', 'webhook_password'],
        'smtp' => ['password'],
    ];
}

/** @return array<string, array<string, string>> */
function flow_utskick_providers_read(): array
{
    // Filen med leverantörsnycklar är kund 1:s. Andra kunder läser den aldrig (egna nycklar kräver schemaändring).
    if (flow_tenant_param() !== 1) {
        return [];
    }
    $path = flow_utskick_providers_path();
    if ($path === '' || !is_file($path)) {
        return [];
    }
    $blob = file_get_contents($path);
    if (!is_string($blob) || strlen($blob) < 29 || !function_exists('openssl_decrypt')) {
        return [];
    }
    $key = flow_utskick_providers_key();
    if (strlen($key) !== 32) {
        return [];
    }
    $plain = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16));
    if (!is_string($plain) || $plain === '') {
        return [];
    }
    $data = json_decode($plain, true);
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    $fields = flow_utskick_secret_fields();
    foreach ($fields as $provider => $names) {
        $row = $data[$provider] ?? null;
        if (!is_array($row)) {
            continue;
        }
        foreach ($names as $name) {
            $value = $row[$name] ?? '';
            if (is_string($value) && $value !== '') {
                $out[$provider][$name] = $value;
            }
        }
    }

    return $out;
}

/** @param array<string, array<string, string>> $data */
function flow_utskick_providers_write(array $data): bool
{
    if (flow_tenant_param() !== 1) {
        return false;
    }
    if (!function_exists('openssl_encrypt')) {
        return false;
    }
    $key = flow_utskick_providers_key();
    if (strlen($key) !== 32) {
        return false;
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if (!is_string($cipher) || strlen($tag) !== 16) {
        return false;
    }
    $path = flow_utskick_providers_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $iv . $tag . $cipher, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    @chmod($path, 0600);

    return true;
}

function flow_utskick_secret_get(string $provider, string $field): string
{
    $fields = flow_utskick_secret_fields();
    if (!isset($fields[$provider]) || !in_array($field, $fields[$provider], true)) {
        return '';
    }
    $all = flow_utskick_providers_read();

    return (string) ($all[$provider][$field] ?? '');
}

function flow_utskick_secret_put(string $provider, string $field, string $value): bool
{
    $fields = flow_utskick_secret_fields();
    if (!isset($fields[$provider]) || !in_array($field, $fields[$provider], true)) {
        return false;
    }
    $value = str_replace(["\r", "\n", "\0"], '', $value);
    if (strlen($value) > 400) {
        return false;
    }
    $all = flow_utskick_providers_read();
    if (!isset($all[$provider])) {
        $all[$provider] = [];
    }
    if ($value === '') {
        unset($all[$provider][$field]);
    } else {
        $all[$provider][$field] = $value;
    }
    if ($all[$provider] === []) {
        unset($all[$provider]);
    }

    return flow_utskick_providers_write($all);
}

function flow_utskick_secret_hint(string $provider, string $field): string
{
    $value = flow_utskick_secret_get($provider, $field);
    if ($value === '') {
        return '';
    }
    if (strlen($value) <= 4) {
        return 'sparad';
    }

    return 'sparad · ' . substr($value, -4);
}
