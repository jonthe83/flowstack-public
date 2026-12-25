<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Open-source direct-access guard, path helpers, and web security headers.

if (!function_exists('flow_deny_if_direct')) {
    function flow_deny_if_direct(string $file): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }
        $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $self = realpath($file);
        if ($script !== false && $self !== false && $script === $self) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            exit;
        }
    }
}

if (!function_exists('flow_shield_write_file')) {
    function flow_shield_write_file(string $path, string $content, int $mode = 0600): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $ok = @file_put_contents($path, $content, LOCK_EX) !== false;
        if ($ok) {
            @chmod($path, $mode);
        }
        return $ok;
    }
}

if (!function_exists('flow_app_web_root')) {
    function flow_app_web_root(): string
    {
        return defined('FLOW_ROOT') ? rtrim((string) FLOW_ROOT, '/') : dirname(__DIR__);
    }
}

if (!function_exists('flow_public_data_dir')) {
    function flow_public_data_dir(): string
    {
        return flow_app_web_root() . '/data';
    }
}

if (!function_exists('flow_config_path')) {
    function flow_config_path(string $key): string
    {
        static $cached = null;
        if ($cached === null) {
            $cached = [];
            $root = flow_app_web_root();
            foreach ([$root . '/data/.private/config.php', $root . '/config.php'] as $candidate) {
                if (is_file($candidate) && is_readable($candidate)) {
                    $loaded = @include $candidate;
                    if (is_array($loaded)) {
                        $cached = $loaded;
                        break;
                    }
                }
            }
        }
        return isset($cached[$key]) && is_string($cached[$key]) ? trim($cached[$key]) : '';
    }
}

if (!function_exists('flow_data_dir')) {
    function flow_data_dir(): string
    {
        foreach ([$GLOBALS['_FLOW_DATA_DIR'] ?? null, getenv('FLOW_DATA_DIR')] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return rtrim(trim($candidate), '/');
            }
        }
        $cfgDir = flow_config_path('data_dir');
        if ($cfgDir !== '') {
            return rtrim($cfgDir, '/');
        }
        return flow_public_data_dir() . '/.private';
    }
}

if (!function_exists('flow_configured_privat_dir')) {
    function flow_configured_privat_dir(): string
    {
        return flow_config_path('privat_dir');
    }
}

if (!function_exists('flow_privat_dir_or')) {
    function flow_privat_dir_or(string $root): string
    {
        $configured = flow_configured_privat_dir();
        if ($configured !== '') {
            return rtrim(str_replace('\\', '/', $configured), '/');
        }
        $clean = rtrim(str_replace('\\', '/', $root), '/');
        return dirname($clean) . '/privat';
    }
}

if (!function_exists('flow_tenant_private_id')) {
    function flow_tenant_private_id(): int
    {
        return 1;
    }
}

if (!function_exists('flow_tenant_private_dir')) {
    function flow_tenant_private_dir(?int $tenant = null): string
    {
        unset($tenant);
        return flow_data_dir();
    }
}

if (!function_exists('flow_tenant_dir')) {
    function flow_tenant_dir(string $sub = ''): string
    {
        $base = flow_data_dir();
        $sub = ltrim(str_replace('\\', '/', $sub), '/');
        return $sub === '' ? $base : $base . '/' . $sub;
    }
}

if (!function_exists('flow_tenant_private_file')) {
    /**
     * Single-tenant private file path helper. Checks primary path under data/.private,
     * falling back to an existing legacy path if provided.
     *
     * @param string[] $legacy
     */
    function flow_tenant_private_file(string $relative, array $legacy = []): string
    {
        $rel = ltrim(str_replace('\\', '/', $relative), '/');
        $primary = flow_data_dir() . '/' . $rel;
        if (is_file($primary)) {
            return $primary;
        }
        foreach ($legacy as $candidate) {
            if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
        return $primary;
    }
}

if (!function_exists('flow_fortnox_tenant_dir')) {
    function flow_fortnox_tenant_dir(): string
    {
        return flow_data_dir() . '/fortnox';
    }
}

if (!function_exists('flow_adopt_private_tree')) {
    function flow_adopt_private_tree(string $from, string $to = ''): void
    {
        unset($from, $to);
    }
}

if (!function_exists('flow_request_is_bokning_index')) {
    function flow_request_is_bokning_index(string $uriPath): bool
    {
        $p = '/' . trim($uriPath, '/');
        return $p === '/bokning' || $p === '/bokning/index.php';
    }
}

if (!function_exists('flow_bokning_apex_target')) {
    function flow_bokning_apex_target(): string
    {
        if (function_exists('flow_config')) {
            $cfg = flow_config();
            $base = is_array($cfg) ? trim((string) ($cfg['public_base'] ?? '')) : '';
            if ($base !== '') {
                return rtrim($base, '/') . '/';
            }
        }
        return '/';
    }
}

if (!function_exists('flow_shield_web')) {
    function flow_shield_web(): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; font-src 'self' data:; frame-ancestors 'self'");
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}

if (!function_exists('flow_config_first')) {
    /** @return array<string, mixed> */
    function flow_config_first(bool $privateFirst = true, bool $reload = false): array
    {
        static $cached = null;
        if ($reload) {
            $cached = null;
        }
        if ($cached !== null) {
            return $cached;
        }
        $root = flow_app_web_root();
        $candidates = $privateFirst
            ? [$root . '/data/.private/config.php', $root . '/config.php']
            : [$root . '/config.php', $root . '/data/.private/config.php'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $loaded = @include $candidate;
                if (is_array($loaded)) {
                    $cached = $loaded;
                    return $cached;
                }
            }
        }
        $cached = [];
        return $cached;
    }
}

if (!function_exists('flow_privatize_config')) {
    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    function flow_privatize_config(array $config): array
    {
        return $config;
    }
}

if (!function_exists('flow_store_path_is_public_data')) {
    function flow_store_path_is_public_data(string $path): bool
    {
        $norm = str_replace('\\', '/', trim($path));
        if ($norm === '') {
            return true;
        }
        $pub = rtrim(str_replace('\\', '/', flow_public_data_dir()), '/');
        $priv = rtrim(str_replace('\\', '/', flow_data_dir()), '/');
        if ($priv !== '' && ($norm === $priv || str_starts_with($norm, $priv . '/'))) {
            return false;
        }
        return $norm === $pub || str_starts_with($norm, $pub . '/');
    }
}

if (!function_exists('flow_private_data_writable')) {
    function flow_private_data_writable(): bool
    {
        $dir = flow_data_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return is_dir($dir) && is_writable($dir);
    }
}

if (!function_exists('flow_data_file')) {
    function flow_data_file(string $name): string
    {
        return flow_data_dir() . '/' . ltrim(str_replace('\\', '/', $name), '/');
    }
}

if (!function_exists('flow_outside_privat_dir')) {
    function flow_outside_privat_dir(): string
    {
        return flow_privat_dir_or(flow_app_web_root());
    }
}

if (!function_exists('flow_login_redirect_after_post')) {
    function flow_login_redirect_after_post(string $to): never
    {
        $target = trim($to) !== '' ? trim($to) : 'index.php';
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('Location: ' . $target, true, 303);
        }
        exit;
    }
}

if (!function_exists('flow_tenant_id') && is_file(__DIR__ . '/tenant.php')) {
    require_once __DIR__ . '/tenant.php';
}
