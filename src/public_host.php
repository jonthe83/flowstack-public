<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    exit;
}

/**
 * Tillåtna värdnamn för absoluta länkar. Ett annat Host-värde används aldrig.
 * app.example.com pekar på samma dokumentrot som app.example.com och canonicaliseras dit.
 *
 * @return array<string, string> värdnamn => https-bas utan avslutande snedstreck
 */
function flow_public_allowlist(): array
{
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $out = [];
    $base = trim((string) ($cfg['public_base'] ?? ''));
    if ($base !== '') {
        $host = parse_url(str_contains($base, '://') ? $base : 'https://' . $base, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $h = strtolower(rtrim($host, '.'));
            $out[$h] = rtrim(str_contains($base, '://') ? $base : 'https://' . $base, '/');
        }
    }
    foreach ((array) ($cfg['public_hosts'] ?? []) as $rawHost) {
        if (!is_string($rawHost) || trim($rawHost) === '') {
            continue;
        }
        $h = strtolower(rtrim(trim($rawHost), '.'));
        if (!isset($out[$h])) {
            $out[$h] = 'https://' . $h;
        }
    }

    return $out;
}

/**
 * Kundens mejlvärd <etikett>.flowstack.se (tenant_domains, egen icke-delad värd) serverar ingen webb: inloggning, inbjudningar,
 * lösenords- och e-signeringslänkar och andra webblänkar går alltid mot app.example.com. Bara allowlist-värdar är webbvärdar,
 * och värdar med serves_web=1 i tenant_domains (kundens egen webbvärd, t.ex. demo.example.com). Utan flaggan, eller när kolumnen
 * eller databasen saknas: mail-only som förut. Läsningen kräver aldrig schema_ddl.
 */
function flow_public_host_is_mail_only(string $host): bool
{
    $host = strtolower($host);
    if (!str_ends_with($host, '.flowstack.se') || isset(flow_public_allowlist()[$host])) {
        return false;
    }

    return !flow_public_host_serves_web($host);
}

/** serves_web=1 för en egen värd i tenant_domains. Minns per förfrågan och värd. Tillåter att kolumnen saknas (då false). */
function flow_public_host_serves_web(string $host): bool
{
    $memo = &$GLOBALS['_FLOW_PUBLIC_HOST_WEB'];
    if (is_array($memo) && array_key_exists($host, $memo)) {
        return $memo[$host];
    }
    $web = false;
    if (function_exists('flow_tenant_mode') && flow_tenant_mode() && function_exists('flow_tenant_config_pdo')) {
        try {
            $pdo = flow_tenant_config_pdo();
            if ($pdo instanceof PDO) {
                require_once __DIR__ . '/tenants/TenantsRepository.php';
                $web = (new FlowTenantsRepository($pdo))->hostServesWeb($host);
            }
        } catch (Throwable) {
            $web = false;
        }
        $memo[$host] = $web; // utan tenantläge eller anslutning: fråga igen när den finns
    }

    return $web;
}

/**
 * Kundens webbadress (https://<värd>) för tenant > 1 med serves_web=1 (egen värd, aktiv kund). Annars null.
 * Tenant 1 och installationer utan tenantläge ger null före all DB-läsning (Flow går alltid dagens kodväg).
 * Läser aldrig Host, så cron/CLI fungerar inom flow_tenant_enter. Minns per tenant (töms i flow_tenant_switch_reset).
 */
function flow_tenant_web_base(int $tenantId, ?FlowTenantsRepository $repo = null): ?string
{
    if ($tenantId <= 1 || !function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return null;
    }
    $memo = &$GLOBALS['_FLOW_TENANT_WEB_BASE'];
    if (is_array($memo) && array_key_exists($tenantId, $memo)) {
        return $memo[$tenantId];
    }
    $base = null;
    try {
        require_once __DIR__ . '/tenants/TenantsRepository.php';
        if ($repo === null) {
            $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
            if (!$pdo instanceof PDO) {
                return null; // ingen anslutning än: minns inte, fråga igen när den finns
            }
            $repo = new FlowTenantsRepository($pdo);
        }
        $host = flow_public_host_normalize((string) $repo->webHostFor($tenantId));
        $base = $host !== '' ? 'https://' . $host : null;
    } catch (Throwable) {
        return null;
    }
    $memo[$tenantId] = $base;

    return $base;
}

/** Bas-URL för länkar som lämnar appen: kundvärden (serves_web=1), annars exakt det flow_public_url ger (config, tillåten Host, base_path). */
function tenant_base_url(int $tenantId): string
{
    return flow_tenant_web_base($tenantId) ?? rtrim(flow_public_url(''), '/');
}

/** @return list<string> */
function flow_public_allowlist_origins(): array
{
    $hosts = [];
    foreach (flow_public_allowlist() as $base) {
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if ($host !== '') {
            $hosts[$host] = true;
        }
    }

    return array_keys($hosts);
}

/** Tom sträng när värden inte är ett vanligt värdnamn (port tas bort). */
function flow_public_host_normalize(string $host): string
{
    // trim() får inte svälja en avslutande radbrytning till ett giltigt värdnamn.
    if ($host === '' || preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/', $host) !== 1) {
        return '';
    }
    $host = strtolower($host);
    if (preg_match('/^([a-z0-9.-]+):([0-9]{1,5})$/', $host, $m) === 1) {
        $host = $m[1];
    }
    if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) !== 1) {
        return '';
    }

    return $host;
}

function flow_public_base_for_host(string $host, string $default): string
{
    $name = flow_public_host_normalize($host);
    $allow = flow_public_allowlist();
    if ($name !== '' && isset($allow[$name])) {
        return $allow[$name];
    }
    $default = rtrim(trim($default), '/');
    if ($default !== '' && preg_match('#^https?://[^\s<>"\']+$#i', $default) === 1) {
        return $default;
    }

    return 'https://flowstack.example.test';
}

function flow_public_url_has_path(string $url): bool
{
    $path = parse_url($url, PHP_URL_PATH);

    return is_string($path) && $path !== '' && $path !== '/';
}

/**
 * Värdbyte bara när config-basen är tom, ogiltig, eller en tillåten bas utan extra sökväg.
 * https://app.example.com/flowstack rörs inte (undermappen).
 */
function flow_public_host_switch_active(string $configured): bool
{
    $configured = trim($configured);
    // Tom eller ogiltig bas: mejlade länkar stannar på platshållaren. Host får inte välja dem.
    if ($configured === '' || preg_match('#^https?://[^\s<>"\']+$#i', $configured) !== 1) {
        return false;
    }
    $base = rtrim($configured, '/');
    if (flow_public_url_has_path($base)) {
        return false;
    }
    $origin = strtolower((string) parse_url($base, PHP_URL_HOST));

    return in_array($origin, flow_public_allowlist_origins(), true);
}

function flow_public_base_resolved(string $configured): string
{
    $configured = trim($configured);
    $valid = $configured !== '' && preg_match('#^https?://[^\s<>"\']+$#i', $configured) === 1;
    if (!$valid) {
        return 'https://flowstack.example.test';
    }
    if (!flow_public_host_switch_active($configured)) {
        return rtrim($configured, '/');
    }

    return flow_public_base_for_host((string) ($_SERVER['HTTP_HOST'] ?? ''), rtrim($configured, '/'));
}

/** Byter bara ursprunget på en tillåten https-adress. Annan värd lämnas orörd. */
function flow_rebase_allowlisted_url(string $url, string $configuredPublicBase): string
{
    $url = rtrim(trim($url), '/');
    if (!flow_public_host_switch_active($configuredPublicBase)) {
        return $url;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if (!in_array($host, flow_public_allowlist_origins(), true)) {
        return $url;
    }
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $query = parse_url($url, PHP_URL_QUERY);
    $out = flow_public_base_resolved($configuredPublicBase) . $path;
    if (is_string($query) && $query !== '') {
        $out .= '?' . $query;
    }

    return $out;
}

/**
 * app.example.com -> https://app.example.com med samma väg och query. /.well-known/ stannar.
 * Tom sträng = ingen omdirigering.
 */
function flow_www_redirect_target(string $host, string $uri): string
{
    if (flow_public_host_normalize($host) !== 'app.example.com') {
        return '';
    }
    $query = '';
    $qpos = strpos($uri, '?');
    if ($qpos !== false) {
        $query = substr($uri, $qpos);
        $uri = substr($uri, 0, $qpos);
    }
    if ($uri === '' || $uri[0] !== '/' || preg_match('/[\x00-\x20\x5c\x7f]/', $uri) === 1) {
        $uri = '/';
        $query = '';
    }
    if ($uri === '/.well-known' || str_starts_with($uri, '/.well-known/')) {
        return '';
    }
    if (preg_match('/[\x00-\x20\x7f]/', $query) === 1) {
        $query = '';
    }

    return 'https://app.example.com' . $uri . $query;
}

function flow_www_redirect_if_needed(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }
    $target = flow_www_redirect_target(
        (string) ($_SERVER['HTTP_HOST'] ?? ''),
        (string) ($_SERVER['REQUEST_URI'] ?? '/')
    );
    if ($target === '') {
        return;
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Location: ' . $target, true, 301);
    }
    exit;
}
