<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * WhatsApp-transport: Off/Test/Live (samma mönster som Inbox Transports.php).
 * Off och Test gör aldrig riktiga HTTP-anrop. Live anropar Metas Cloud API.
 * Kontrollerar feature-flagga och send_guard innan utskick.
 */

interface WhatsappTransport
{
    public function mode(): string;

    /** @return array{ok: bool, wa_message_id: string, error: string, transport: string} */
    public function sendText(string $to, string $body): array;

    /** @return array{ok: bool, wa_message_id: string, error: string, transport: string} */
    public function sendTemplate(string $to, string $templateName, string $languageCode, array $components): array;
}

final class OffWhatsappTransport implements WhatsappTransport
{
    public function mode(): string
    {
        return 'off';
    }

    public function sendText(string $to, string $body): array
    {
        flow_whatsapp_transport_remember('off', ['to' => $to, 'body' => $body, 'kind' => 'text']);

        return ['ok' => false, 'wa_message_id' => '', 'error' => 'WhatsApp är inte aktiverat.', 'transport' => 'off'];
    }

    public function sendTemplate(string $to, string $templateName, string $languageCode, array $components): array
    {
        flow_whatsapp_transport_remember('off', ['to' => $to, 'template' => $templateName, 'kind' => 'template']);

        return ['ok' => false, 'wa_message_id' => '', 'error' => 'WhatsApp är inte aktiverat.', 'transport' => 'off'];
    }
}

final class TestWhatsappTransport implements WhatsappTransport
{
    public function mode(): string
    {
        return 'test';
    }

    public function sendText(string $to, string $body): array
    {
        flow_whatsapp_transport_remember('test', ['to' => $to, 'body' => $body, 'kind' => 'text']);

        return ['ok' => true, 'wa_message_id' => 'test_' . substr(hash('sha256', $to . $body), 0, 12), 'error' => '', 'transport' => 'test'];
    }

    public function sendTemplate(string $to, string $templateName, string $languageCode, array $components): array
    {
        flow_whatsapp_transport_remember('test', ['to' => $to, 'template' => $templateName, 'kind' => 'template']);

        return ['ok' => true, 'wa_message_id' => 'test_tpl_' . substr(hash('sha256', $to . $templateName), 0, 12), 'error' => '', 'transport' => 'test'];
    }
}

final class LiveWhatsappTransport implements WhatsappTransport
{
    public function mode(): string
    {
        return 'live';
    }

    public function sendText(string $to, string $body): array
    {
        $cfg = flow_whatsapp_config();
        $phoneId = (string) ($cfg['phone_number_id'] ?? '');
        $token = (string) ($cfg['access_token'] ?? '');
        if ($phoneId === '' || $token === '') {
            return ['ok' => false, 'wa_message_id' => '', 'error' => 'WhatsApp ej konfigurerat.', 'transport' => 'live'];
        }
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ];

        return $this->post($phoneId, $token, $payload);
    }

    public function sendTemplate(string $to, string $templateName, string $languageCode, array $components): array
    {
        $cfg = flow_whatsapp_config();
        $phoneId = (string) ($cfg['phone_number_id'] ?? '');
        $token = (string) ($cfg['access_token'] ?? '');
        if ($phoneId === '' || $token === '') {
            return ['ok' => false, 'wa_message_id' => '', 'error' => 'WhatsApp ej konfigurerat.', 'transport' => 'live'];
        }
        $template = ['name' => $templateName, 'language' => ['code' => $languageCode]];
        if ($components !== []) {
            $template['components'] = $components;
        }
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ];

        return $this->post($phoneId, $token, $payload);
    }

    /** @return array{ok: bool, wa_message_id: string, error: string, transport: string} */
    private function post(string $phoneId, string $token, array $payload): array
    {
        $url = 'https://graph.facebook.com/v21.0/' . rawurlencode($phoneId) . '/messages';
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return ['ok' => false, 'wa_message_id' => '', 'error' => 'JSON-kodning misslyckades.', 'transport' => 'live'];
        }

        $hook = $GLOBALS['_FLOW_WHATSAPP_HTTP'] ?? null;
        if (is_callable($hook)) {
            $r = $hook($url, $json, $token);
        } else {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'wa_message_id' => '', 'error' => 'curl_init misslyckades.', 'transport' => 'live'];
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                ],
                CURLOPT_TIMEOUT => 15,
            ]);
            // Anslutningen ligger kvar: anropet skriver och meddelanderaden sparas efteråt.
            $resp = flow_isolation_curl_exec($ch, 'whatsapp');
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $r = ['code' => $code, 'body' => is_string($resp) ? $resp : ''];
        }

        $code = (int) ($r['code'] ?? 0);
        $body = json_decode((string) ($r['body'] ?? ''), true);
        $waId = '';
        if (is_array($body) && isset($body['messages'][0]['id'])) {
            $waId = (string) $body['messages'][0]['id'];
        }
        if ($code >= 200 && $code < 300 && $waId !== '') {
            return ['ok' => true, 'wa_message_id' => $waId, 'error' => '', 'transport' => 'live'];
        }
        $err = is_array($body) && isset($body['error']['message']) ? (string) $body['error']['message'] : 'HTTP ' . $code;

        return ['ok' => false, 'wa_message_id' => '', 'error' => $err, 'transport' => 'live'];
    }
}

// ---- Transport-väljare ----

function flow_whatsapp_transport_mode(): string
{
    $global = $GLOBALS['FLOW_WHATSAPP_TRANSPORT'] ?? null;
    if (is_string($global) && in_array($global, ['off', 'test', 'live'], true)) {
        return $global;
    }

    return flow_whatsapp_configured() ? 'live' : 'off';
}

function flow_whatsapp_transport(): WhatsappTransport
{
    return match (flow_whatsapp_transport_mode()) {
        'test' => new TestWhatsappTransport(),
        'live' => new LiveWhatsappTransport(),
        default => new OffWhatsappTransport(),
    };
}

// ---- Send gate (wrapper, rör ej send_guard*) ----

/**
 * Spärr för utgående WhatsApp. Kontrollerar:
 * 1. Feature-flagga (module_whatsapp)
 * 2. Transport-läge (off → spärr)
 * 3. 24h-fönster för fritext / template-krav
 *
 * Rör ALDRIG src/send_guard* — egen kontroll.
 *
 * @return array{ok: bool, error: string, needs_template: bool}
 */
function flow_whatsapp_send_gate(string $to, string $body, string $lastCustomerAt, bool $isTemplate): array
{
    if (!flow_whatsapp_enabled()) {
        return ['ok' => false, 'error' => 'WhatsApp är inte aktiverat för den här kunden.', 'needs_template' => false];
    }
    if (!flow_whatsapp_configured()) {
        return ['ok' => false, 'error' => 'WhatsApp-nycklar saknas.', 'needs_template' => false];
    }
    $mode = flow_whatsapp_transport_mode();
    if ($mode === 'off') {
        return ['ok' => false, 'error' => 'WhatsApp-transport är avstängd.', 'needs_template' => false];
    }
    $sessionOpen = flow_whatsapp_session_open($lastCustomerAt);
    if (!$sessionOpen && !$isTemplate) {
        return ['ok' => false, 'error' => '24-timmarsfönstret har gått ut. Använd en godkänd mall.', 'needs_template' => true];
    }

    return ['ok' => true, 'error' => '', 'needs_template' => !$sessionOpen];
}

/** @param array<string, mixed> $message */
function flow_whatsapp_transport_remember(string $mode, array $message): void
{
    $log = $GLOBALS['_FLOW_WHATSAPP_TRANSPORT_LOG'] ?? [];
    if (!is_array($log)) {
        $log = [];
    }
    $log[] = ['mode' => $mode, 'message' => $message];
    $GLOBALS['_FLOW_WHATSAPP_TRANSPORT_LOG'] = $log;
}

/** @return list<array<string, mixed>> */
function flow_whatsapp_transport_log(): array
{
    $log = $GLOBALS['_FLOW_WHATSAPP_TRANSPORT_LOG'] ?? [];

    return is_array($log) ? $log : [];
}
