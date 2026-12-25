<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/kontakt_ext.php';
require_once __DIR__ . '/address/ExtractApi.php';
require_once __DIR__ . '/kontakter_set_region.php';


/** Länen i Grok-frågan. Kundens egna (kroken `templates`, address_region_text) annars hela Sverige. */
function flow_address_region_text(string $company): string
{
    $text = flow_kontakt_ext('address_region_text', null, $company);

    return is_string($text) && $text !== '' ? $text : 'Sverige';
}

/** Anropets innehåll. Aldrig tools, web_search eller x_search: kostnaden ska vara ett enda modellsvar (KOM xAI-kostnad). */
function flow_address_grok_body(string $name, string $street, string $area): ?string
{
    $prompt = 'Ange postnummer och ort för personens gatuadress, bara i ' . $area
        . '. Svara bara med JSON {"postal":"fem siffror","city":"ort","confidence":0.0}. Du har ingen sökning: gissa inte, och sätt confidence under 0.8 om du är osäker.';
    $body = json_encode([
        'model' => 'grok-4-fast',
        'input' => $prompt . "\nNamn: " . $name . "\nGata: " . $street,
    ], JSON_UNESCAPED_UNICODE);

    return is_string($body) ? $body : null;
}

/** @return array<string, mixed> */
function flow_address_grok_live(string $company, string $name, string $street): array
{
    if (function_exists('flow_address_http_locked') && flow_address_http_locked()) {
        return [];
    }
    if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
        return [];
    }
    if (!function_exists('flow_xai_key_current')) {
        return [];
    }
    $cfg = flow_xai_key_current();
    $key = is_array($cfg) ? trim((string) ($cfg['key'] ?? '')) : '';
    if ($key === '') {
        return [];
    }
    $area = flow_address_region_text($company);
    $body = flow_address_grok_body($name, $street, $area);
    if ($body === null) {
        return [];
    }
    // Tidsboxen för ortuppslaget: ingen tid kvar, inget anrop. Annars tar anropet det som är kvar.
    $timeout = function_exists('flow_reminder_ort_timeout_cap') ? flow_reminder_ort_timeout_cap(12) : 12;
    if ($timeout < 1) {
        return [];
    }
    // Offertko: under 5 s kvar hinner Grok inte svara (tar 8–12 s), så anropet bränner bara tid från xAI-svaret.
    if ($timeout < 5 && !empty($GLOBALS['_FLOW_QUOTE_DRAIN_OWN_JOB'])) {
        return [];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'timeout' => $timeout,
        'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $key . "\r\n",
        'content' => $body,
    ]]);
    // Anslutningen ligger kvar: anropet skriver eller en databasrad sparas efteråt.
    $raw = flow_integration_run('xai', 'responses', 'https://api.x.ai/v1/responses', function () use ($ctx) {
        return flow_isolation_http_get('https://api.x.ai/v1/responses', false, $ctx, 'xai');
    }, false);
    // Transporten ger ingen statuskod här: 0 betyder okänd status (aldrig gissad 200).
    flow_xai_call_record('responses', 0, $raw);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    $text = flow_address_grok_text(is_array($decoded) ? $decoded : []);
    if (preg_match('/\{.*\}/s', $text, $m) !== 1) {
        return [];
    }
    $hit = json_decode($m[0], true);
    return is_array($hit) ? $hit : [];
}
