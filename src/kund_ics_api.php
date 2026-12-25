<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kalenderprenumeration (ICS), ut-only mot kunddata (enda skrivning: last_used_at på token, högst var 10:e minut): GET index.php?p=api&r=ics&t=<token>. Ingen session, inga kakor; tenant från värdnamnet
 * som en webhook (aldrig från anropet). Själva svaret byggs av kundens krok http_hooks['ics'] (callable(PDO, string $metod, array $get): array{0:int,1:list<string>,2:string});
 * tenant utan kroken får 404, så vägen är inert för alla andra kunder.
 */
function flow_kund_ics_request(): bool
{
    return (string) ($_GET['p'] ?? '') === 'api' && (string) ($_GET['r'] ?? '') === 'ics';
}

/** Före bootstrap: ingen session, tenant som för en webhook. */
function flow_kund_ics_prepare(): void
{
    if (!flow_kund_ics_request()) {
        return;
    }
    $GLOBALS['FLOW_NO_SESSION'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_WEBHOOK_TENANT'] = true;
    $GLOBALS['_FLOW_KUND_ICS'] = true;
}

/** Efter bootstrap: svarar och avslutar. Gör inget för andra sidor. */
function flow_kund_ics_enforce(): void
{
    if (empty($GLOBALS['_FLOW_KUND_ICS']) || !flow_kund_ics_request()) {
        return;
    }
    $GLOBALS['_FLOW_TIMING_LOG_DONE'] = true;
    $hooks = flow_ext('http_hooks');
    $handler = is_array($hooks) ? ($hooks['ics'] ?? null) : null;
    $status = 404;
    $headers = ['Content-Type: text/plain; charset=utf-8', 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff', 'X-Robots-Tag: noindex'];
    $body = "Not found\n";
    if (is_callable($handler)) {
        try {
            [$status, $headers, $body] = $handler(flow_store()->pdo(), strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), $_GET);
        } catch (Throwable $e) {
            flow_log_app_error('ics', get_class($e)); // bara klassen: aldrig $_GET, URI eller token
            $status = 500;
            $body = "Error\n";
        }
    }
    if (!headers_sent()) {
        header_remove('Set-Cookie');
        http_response_code($status);
        foreach ($headers as $line) {
            header($line);
        }
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'HEAD') {
        echo $body;
    }
    exit;
}
