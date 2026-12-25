<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Villkor (CLA-157). Ny version = ny fil src/villkor/<version>.html + ny konstant här. Texten är statisk, redan escapad HTML.
 */
const FLOW_VILLKOR_VERSION = '2026-12-14';
const FLOW_VILLKOR_MISSING = 'Du behöver godkänna villkoren för att logga in.';

function flow_villkor_html(string $version = FLOW_VILLKOR_VERSION): string
{
    $file = __DIR__ . '/villkor/' . $version . '.html';

    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $version) === 1 && is_file($file) ? (string) file_get_contents($file) : '';
}

/** Bockrutan i inloggningsformuläret. «villkoren» länkar till villkorssidan i ny flik. */
function flow_villkor_checkbox_html(): string
{
    $href = htmlspecialchars(function_exists('flow_url') ? flow_url('villkor.php') : '/villkor.php', ENT_QUOTES, 'UTF-8');

    return '<label class="login-check"><input id="villkor" type="checkbox" name="villkor" value="1" required> Jag godkänner <a href="' . $href . '" target="_blank" rel="noopener">villkoren</a></label>';
}

/** Server-sidans kontroll: bara en ikryssad ruta räknas. */
function flow_villkor_posted(): bool
{
    return (string) ($_POST['villkor'] ?? '') === '1';
}

/** Hela villkorssidan. Ingen inloggning, ingen kunddata. */
function flow_villkor_page(): string
{
    $v = htmlspecialchars(FLOW_VILLKOR_VERSION, ENT_QUOTES, 'UTF-8');

    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Villkor – Flowstack</title><style>'
        . 'body{margin:0;background:#fff;color:#1A1F27;font:16px/1.6 Geist,Inter,system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:720px;margin:0 auto;padding:32px 20px 64px}'
        . 'h1{font-size:28px;line-height:1.2;margin:0 0 4px}h2{font-size:22px;margin:40px 0 8px;padding-top:16px;border-top:1px solid #d9dee5}'
        . 'h3{font-size:17px;margin:28px 0 4px}a{color:#2F7FBF}.ver{color:#5b6573;margin:0 0 24px}'
        . '.villkor-tabell{overflow-x:auto}table{border-collapse:collapse;font-size:14px}th,td{border:1px solid #d9dee5;padding:6px 8px;text-align:left;vertical-align:top}'
        . 'code{font-size:.92em}</style></head><body><main><h1>Flowstack – juridiska villkor</h1><p class="ver">Version ' . $v . '</p>'
        . flow_villkor_html() . '</main></body></html>';
}

/** Skriver beviset vid lyckad inloggning. Fel loggas utan uppgifter; inloggningen stoppas inte. */
function flow_villkor_record(array $acct): void
{
    try {
        $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
        if (!$pdo instanceof PDO) {
            return;
        }
        require_once __DIR__ . '/villkor/VillkorRepository.php';
        $repo = new FlowVillkorRepository($pdo);
        $repo->ensure();
        $repo->record((int) ($acct['tenant_id'] ?? 0), (int) ($acct['id'] ?? 0), FLOW_VILLKOR_VERSION, flow_pwlogin_sql_time(flow_auth_now()));
    } catch (Throwable $e) {
        error_log('villkor: beviset kunde inte sparas: ' . get_class($e));
    }
}
