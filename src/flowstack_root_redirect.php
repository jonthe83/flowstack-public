<?php

declare(strict_types=1);

/**
 * 301 från /flowstack/<väg> till /<väg> när root-uppladdningen lagt dit markören.
 * Query-strängen följer med. Loopia har nginx framför Apache, så .htaccess räcker inte.
 */
function flow_flowstack_root_redirect_target(string $uri, string $query): string
{
    if (preg_match('/[\r\n\x00]/', $uri) === 1) {
        return str_contains($uri, '/flowstack') ? '/' : '';
    }
    $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?? '/'));
    if ($path !== '/flowstack' && !str_starts_with($path, '/flowstack/')) {
        return '';
    }
    if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\n") || str_contains($path, "\r")) {
        return '/';
    }
    $rest = substr($path, strlen('/flowstack'));
    if ($rest === '' || $rest === false) {
        $rest = '/';
    }
    if ($rest[0] !== '/') {
        $rest = '/' . $rest;
    }
    if (preg_match('/[\r\n]/', $query) === 1) {
        $query = '';
    }

    return $rest . ($query !== '' ? '?' . $query : '');
}

function flow_flowstack_root_redirect_if_marked(string $root): void
{
    if (!is_file($root . '/flowstack/.root-redirect')) {
        return;
    }
    $target = flow_flowstack_root_redirect_target(
        (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        (string) ($_SERVER['QUERY_STRING'] ?? '')
    );
    if ($target === '') {
        return;
    }
    flow_flowstack_root_redirect_exit($target);
}

function flow_flowstack_root_redirect_send(): void
{
    $target = flow_flowstack_root_redirect_target(
        (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        (string) ($_SERVER['QUERY_STRING'] ?? '')
    );
    flow_flowstack_root_redirect_exit($target !== '' ? $target : '/');
}

function flow_flowstack_root_redirect_exit(string $target): void
{
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Location: ' . $target, true, 301);
    }
    exit;
}
