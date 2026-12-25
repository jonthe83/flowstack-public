<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/brand.php';
flow_deny_if_direct(__FILE__);

/**
 * Ikoner och manifest per varumärke: märkets `icon` (kunder/<mapp>/brand.php) eller 'flowstack'
 * (delad värd före inloggning, tenant 2+, demon). Ingen databas, inget utskick.
 */
function flow_brand_icon_key(): string
{
    try {
        if (function_exists('flow_brand')) {
            $brand = flow_brand();

            return (string) ($brand['icon'] ?? 'flowstack');
        }
        $authed = function_exists('flow_auth_ok') && flow_auth_ok();
        if (!$authed && function_exists('flow_host_is_shared') && flow_host_is_shared()) {
            return 'flowstack';
        }
        $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
        // Valideringen (^[a-z0-9_]+$) finns på ett ställe: flow_brand_builtin().
        return function_exists('flow_brand_builtin') ? (string) (flow_brand_builtin($tenant)['icon'] ?? 'flowstack') : 'flowstack';
    } catch (Throwable) {
        return 'flowstack';
    }
}

/** @return array{key:string,name:string,manifest_name:string,short_name:string,dir:string,theme_color:string,background_color:string,mask_color:string} */
function flow_brand_icon_profile(?string $key = null): array
{
    $key = $key ?? flow_brand_icon_key();
    $name = $key === 'flow' ? 'FLOW' : 'Flowstack';
    $key = $key === 'flow' ? 'flow' : 'flowstack';

    return [
        'key' => $key,
        'name' => $name,
        'manifest_name' => $name,
        'short_name' => $name,
        'dir' => 'assets/icons/' . $key,
        'theme_color' => '#0A1630',
        'background_color' => '#0A1630',
        'mask_color' => '#0A1630',
    ];
}

function flow_brand_head_icons_html(?string $themeColor = null, bool $includeMetaApp = true): string
{
    $p = flow_brand_icon_profile();
    $d = $p['dir'];
    $theme = $themeColor ?? $p['theme_color'];
    $mask = $p['key'] === 'flowstack' ? 'mask-icon.svg' : 'favicon.svg';
    $h = static fn(string $s): string => e($s);
    $out = [
        '<link rel="icon" href="' . $h(flow_asset_url($d . '/favicon.ico')) . '" sizes="48x48">',
        '<link rel="icon" type="image/svg+xml" href="' . $h(flow_asset_url($d . '/favicon.svg')) . '">',
        '<link rel="icon" type="image/png" sizes="32x32" href="' . $h(flow_asset_url($d . '/favicon-32x32.png')) . '">',
        '<link rel="icon" type="image/png" sizes="16x16" href="' . $h(flow_asset_url($d . '/favicon-16x16.png')) . '">',
        '<link rel="apple-touch-icon" sizes="180x180" href="' . $h(flow_asset_url($d . '/apple-touch-icon.png')) . '">',
        '<link rel="mask-icon" href="' . $h(flow_asset_url($d . '/' . $mask)) . '" color="' . $h($p['mask_color']) . '">',
        '<link rel="manifest" href="' . $h(flow_url('index.php?p=manifest')) . '" crossorigin="use-credentials">',
        '<meta name="theme-color" content="' . $h($theme) . '">',
        '<meta name="msapplication-TileColor" content="' . $h($p['background_color']) . '">',
        '<meta name="msapplication-TileImage" content="' . $h(flow_asset_url($d . '/icon-192.png')) . '">',
    ];
    if ($includeMetaApp) {
        $out[] = '<meta name="apple-mobile-web-app-capable" content="yes">';
        $out[] = '<meta name="apple-mobile-web-app-title" content="' . $h($p['short_name']) . '">';
        $out[] = '<meta name="application-name" content="' . $h($p['name']) . '">';
        $out[] = '<meta name="mobile-web-app-capable" content="yes">';
    }

    return "    " . implode("\n    ", $out) . "\n";
}

/** @return array<string,mixed> */
function flow_brand_manifest_data(): array
{
    $p = flow_brand_icon_profile();
    $icons = [];
    foreach ([192, 512, 1024] as $size) {
        foreach (['any' => '', 'maskable' => '-maskable'] as $purpose => $suffix) {
            $icons[] = [
                'src' => flow_asset_url($p['dir'] . '/icon-' . $size . $suffix . '.png'),
                'sizes' => $size . 'x' . $size,
                'type' => 'image/png',
                'purpose' => $purpose,
            ];
        }
    }

    return [
        'name' => $p['manifest_name'],
        'short_name' => $p['short_name'],
        'start_url' => flow_url(''),
        'display' => 'standalone',
        'background_color' => $p['background_color'],
        'theme_color' => $p['theme_color'],
        'icons' => $icons,
    ];
}

function flow_brand_manifest_respond(): never
{
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo json_encode(flow_brand_manifest_data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
