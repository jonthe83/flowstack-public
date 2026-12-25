<?php

declare(strict_types=1);

/**
 * Grok/xAI-nyckeln per kund. flow_xai_key_for_tenant() är den ENDA vägen till nyckeln (tests/xai_single_path_test.php
 * låser det). Ingen annan kod får läsa XAI_API_KEY eller inkorg-llm.json.
 *
 * Kund ≠ 1: bara den egna krypterade raden `xai` i tenant_secrets. Aldrig fil, miljönyckel eller kund 1:s data.
 * Kund 1 (FLOW), som förut: SQL-raden, annars tenants/1/llm/inkorg-llm.json (med engångskopian från secrets/), annars XAI_API_KEY.
 * Inget skrivs automatiskt: ingen import fil → SQL. Utan nyckel ges null och ingen xAI-anrop görs.
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant_secrets.php';

const FLOW_XAI_URL = 'https://api.x.ai/v1/chat/completions';
const FLOW_XAI_SECRET = 'xai';

/** Kundens gamla nyckelfil (tenants/{id}/llm/inkorg-llm.json). Kund 1 får engångskopian från den gamla secrets/-filen. */
function flow_inkorg_llm_path(): string
{
    // Den gamla secrets/-filen är FLOW:s. Andra kunder får aldrig ärva den.
    $legacy = flow_tenant_private_id() === 1 ? [flow_data_dir() . '/secrets/inkorg-llm.json'] : [];

    return flow_tenant_private_file('llm/inkorg-llm.json', $legacy);
}

function flow_xai_isolated(): bool
{
    return function_exists('flow_isolation_active') && flow_isolation_active();
}

/** Valet av kund har fallerat: ingen nyckel ges, ingen skrivning görs (annars skulle allt hamna hos kund 1). */
function flow_xai_tenant_failed(): bool
{
    return !empty($GLOBALS['_FLOW_TENANT_FAILED']);
}

/**
 * @param array<string, mixed> $src
 * @return array<string, mixed>
 */
function flow_xai_shape(array $src, string $key, string $source, string $url): array
{
    $out = ['key' => $key, 'url' => $url, 'model' => 'grok-4.7', 'reasoning_effort' => 'medium', 'source' => $source];
    foreach (['classify_model', 'classify_reasoning_effort', 'answer_model', 'answer_reasoning_effort'] as $f) {
        $out[$f] = trim((string) ($src[$f] ?? ''));
    }
    // reasoning_effort ur filen styr klassningens reserv (classify_call läser det fältet).
    $out['file_reasoning_effort'] = trim((string) ($src['reasoning_effort'] ?? ''));
    $out['saved_at'] = trim((string) ($src['saved_at'] ?? ''));

    return $out;
}

/** @return array<string, mixed>|null raden i tenant_secrets för den här kunden, null när den saknas eller SQL inte går att nå. */
function flow_xai_sql_row(): ?array
{
    if (flow_xai_isolated()) {
        return null;
    }
    try {
        $r = flow_secret_lookup_cached(FLOW_XAI_SECRET);
    } catch (Throwable) {
        return null;
    }

    return $r['status'] === 'ok' && is_array($r['value']) ? $r['value'] : null;
}

/** @return array<string, mixed>|null kund 1:s fil. Bara anropad för kund 1. */
function flow_xai_tenant1_file(): ?array
{
    clearstatcache(); // engångskopian i flow_tenant_private_file läser filstorleken: en tömd fil ska fyllas på igen
    $path = flow_inkorg_llm_path();
    $cfg = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

    return is_array($cfg) ? $cfg : null;
}

/**
 * Nyckeln och inställningarna för kund $tenant, bara när förfrågan körs som den kunden. Annars null.
 * Nyckeln lämnas till transporten och skrivs aldrig ut, loggas eller visas.
 *
 * @return array{key: string, url: string, model: string, reasoning_effort: string, source: string, classify_model: string, classify_reasoning_effort: string, answer_model: string, answer_reasoning_effort: string, file_reasoning_effort: string, saved_at: string}|null
 */
function flow_xai_key_for_tenant(int $tenant): ?array
{
    if ($tenant < 1 || flow_xai_tenant_failed() || $tenant !== flow_tenant_config_tenant()) {
        return null;
    }
    $sql = flow_xai_sql_row();
    $key = $sql === null ? '' : trim((string) ($sql['key'] ?? ''));
    if ($key !== '') {
        return flow_xai_shape($sql ?? [], $key, 'sql', FLOW_XAI_URL);
    }
    if ($tenant !== 1) {
        return null;
    }
    $file = flow_xai_tenant1_file();
    $key = $file === null ? '' : trim((string) ($file['key'] ?? ''));
    $source = 'fil';
    if ($key === '') {
        $key = trim((string) (getenv('XAI_API_KEY') ?: ''));
        $source = 'env';
    }
    if ($key === '') {
        return null;
    }
    $url = $file !== null && !empty($file['url']) ? (string) $file['url'] : FLOW_XAI_URL;

    return flow_xai_shape($file ?? [], $key, $source, $url);
}

/** Nyckeln för den kund förfrågan kör som. */
function flow_xai_key_current(): ?array
{
    return flow_xai_key_for_tenant(flow_tenant_config_tenant());
}

/**
 * Status för kortet och läs-hooken. Aldrig nyckel, längd, prefix eller hash.
 *
 * @return array{connected: bool, source: string, old_file_ignored: bool, saved_at: string}
 */
function flow_xai_status(): array
{
    $cfg = flow_xai_key_current();
    $oldFile = false;
    if (flow_tenant_config_tenant() !== 1) {
        $path = flow_inkorg_llm_path();
        // «{}» är en avvecklad fil (Ta bort skrev det förut): bara en fil med innehåll räknas.
        $oldFile = is_file($path) && (int) @filesize($path) > 2;
    }

    return [
        'connected' => $cfg !== null,
        'source' => $cfg === null ? 'none' : (string) $cfg['source'],
        'old_file_ignored' => $oldFile && $cfg === null,
        'saved_at' => $cfg === null ? '' : (string) $cfg['saved_at'],
    ];
}

/**
 * Sparar nyckeln krypterat i SQL (tenant_secrets, namn xai). Kund 1 faller tillbaka på sin fil om SQL inte går att nå,
 * andra kunder får aldrig en filreserv. Kastar InvalidArgumentException vid ogiltig nyckel, RuntimeException när det inte gick.
 */
function flow_xai_key_save(string $key, string $model): void
{
    $key = trim($key);
    $model = trim($model) !== '' ? trim($model) : 'grok-4.7';
    if (!preg_match('/^[A-Za-z0-9_\-\.]{20,200}$/', $key) || !preg_match('/^[A-Za-z0-9_\-\.]{2,80}$/', $model)) {
        throw new InvalidArgumentException('Ogiltig nyckel eller modell.');
    }
    if (flow_xai_tenant_failed()) {
        throw new RuntimeException('Kunde inte spara.');
    }
    $tenant = flow_tenant_config_tenant();
    // Övriga inställningar (classify_model m.fl.) följer med: kund 1 från sin fil, så att SQL-raden inte ändrar något.
    $prev = $tenant === 1 ? (flow_xai_tenant1_file() ?? []) : [];
    $row = flow_xai_sql_row();
    if ($row !== null) {
        $prev = $row;
    }
    $keep = array_intersect_key($prev, array_flip(['classify_model', 'classify_reasoning_effort', 'answer_model', 'answer_reasoning_effort', 'reasoning_effort']));
    $value = $keep + ['key' => $key, 'model' => $model, 'saved_at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d')];
    $stored = false;
    if (!flow_xai_isolated()) {
        flow_secret_reopen_pdo();
        $stored = flow_secret_put(FLOW_XAI_SECRET, $value);
    }
    if ($stored) {
        return;
    }
    if ($tenant !== 1) {
        throw new RuntimeException('Kunde inte spara.');
    }
    flow_xai_tenant1_file_write($value);
}

/** Kund 1:s gamla fil, som förut (bara när SQL inte går att nå). */
function flow_xai_tenant1_file_write(array $value): void
{
    $path = flow_tenant_private_file('llm/inkorg-llm.json');
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte skapa katalogen för modellnyckeln.');
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $mask = umask(0077);
    $ok = file_put_contents($tmp, json_encode($value), LOCK_EX) !== false;
    umask($mask);
    if (!$ok) {
        @unlink($tmp);
        throw new RuntimeException('Kunde inte skriva modellnyckeln.');
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Kunde inte spara modellnyckeln.');
    }
    @chmod($path, 0600);
}

/**
 * Tar bort kundens nyckel. SQL-raden raderas. Kund 1 får dessutom sin fil tömd ({}), annars skulle filen eller
 * miljönyckeln ta över; andra kunders gamla fil rörs inte (den ignoreras av resolvern). true när inget är kvar att använda.
 */
function flow_xai_key_remove(): bool
{
    if (flow_xai_tenant_failed()) {
        return false;
    }
    $ok = true;
    if (!flow_xai_isolated()) {
        flow_secret_reopen_pdo();
        $status = flow_secret_lookup(FLOW_XAI_SECRET, false)['status'];
        // «unavailable» är inget bevis för att raden saknas: bara kund 1 (filfallback) får räkna det som borttaget.
        $gone = $status === 'missing' || ($status === 'unavailable' && flow_tenant_config_tenant() === 1);
        $ok = $gone || flow_secret_delete(FLOW_XAI_SECRET);
    }
    if (flow_tenant_config_tenant() === 1 && function_exists('flow_integ_file_write')) {
        $ok = flow_integ_file_write(flow_inkorg_llm_path(), []) && $ok;
    }

    return $ok;
}

/**
 * En rad per riktigt xAI-anrop i log_lines (kind xai_call): op, http-status och tokenantal. Ingen text, ingen nyckel.
 * Bara räkning, inget tak. Kastar aldrig.
 */
function flow_xai_call_record(string $op, int $status, string|false $body): void
{
    if (!function_exists('flow_log_line_append_raw')) {
        return;
    }
    try {
        $usage = is_string($body) ? (json_decode($body, true)['usage'] ?? null) : null;
        $usage = is_array($usage) ? $usage : [];
        $line = json_encode([
            'at' => (new DateTimeImmutable('now', new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm')))->format('c'),
            'uid' => bin2hex(random_bytes(6)),
            'op' => preg_replace('/[^a-z_]/', '', strtolower($op)),
            'http' => $status,
            'in' => (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0),
            'out' => (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0),
        ], JSON_UNESCAPED_UNICODE);
        if (is_string($line)) {
            flow_log_line_append_raw('xai_call', $line);
        }
    } catch (Throwable) {
        // Räkningen får aldrig stoppa ett anrop.
    }
}

/** Antal xAI-anrop för den här kunden de senaste $hours timmarna. 0 när loggen inte går att nå. */
function flow_xai_calls_since(int $hours): int
{
    try {
        $pdo = function_exists('flow_log_pdo') && function_exists('flow_log_line_count_since') ? flow_log_pdo() : null;
        if (!$pdo instanceof PDO) {
            return 0;
        }
        $since = (new DateTimeImmutable('now', new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm')))->modify('-' . max(1, $hours) . ' hours')->format('c');

        return flow_log_line_count_since($pdo, 'xai_call', $since);
    } catch (Throwable) {
        return 0;
    }
}
