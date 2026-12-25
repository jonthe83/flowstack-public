<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * WhatsApp Business Cloud API — domänlogik.
 *
 * Bakom feature-flagga module_whatsapp (default av). Tenant-isolerat.
 * Skyddade filer (send_guard*, flags.php) rör ej.
 */

// ---- Feature-flagga ----

function flow_whatsapp_enabled(): bool
{
    // Saknad nyckel (kund utan modulen i schemat) ska ge av, inte flow_app_module_on:s standard på.
    return function_exists('flow_app_settings') && (flow_app_settings()['module_whatsapp'] ?? false) === true;
}

// ---- Konfiguration per tenant (krypterad i tenant_secrets) ----

function flow_whatsapp_config(): array
{
    if (!function_exists('flow_secret_lookup_cached')) {
        return [];
    }
    $r = flow_secret_lookup_cached('whatsapp');

    return $r['status'] === 'ok' && is_array($r['value']) ? $r['value'] : [];
}

function flow_whatsapp_configured(): bool
{
    $c = flow_whatsapp_config();

    return ($c['phone_number_id'] ?? '') !== '' && ($c['access_token'] ?? '') !== '';
}

function flow_whatsapp_verify_token(): string
{
    return (string) (flow_whatsapp_config()['verify_token'] ?? '');
}

function flow_whatsapp_app_secret(): string
{
    return (string) (flow_whatsapp_config()['app_secret'] ?? '');
}

// ---- HMAC-SHA256 signaturkontroll ----

function flow_whatsapp_verify_signature(string $rawBody, string $signatureHeader): bool
{
    return flow_whatsapp_signature_ok($rawBody, $signatureHeader, flow_whatsapp_app_secret());
}

/** Signaturkontroll mot en given app_secret (tom hemlighet eller tom body ger alltid false). */
function flow_whatsapp_signature_ok(string $rawBody, string $signatureHeader, string $secret): bool
{
    if ($secret === '' || $rawBody === '') {
        return false;
    }
    $prefix = 'sha256=';
    if (!str_starts_with($signatureHeader, $prefix)) {
        return false;
    }
    $given = substr($signatureHeader, strlen($prefix));

    return hash_equals(hash_hmac('sha256', $rawBody, $secret), $given);
}

// ---- Tenant-routing av inkommande webhook (phone_number_id → kund) ----

/** Alla phone_number_id i payloaden (metadata per change), unika. @return list<string> */
function flow_whatsapp_payload_phone_ids(array $payload): array
{
    $ids = [];
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            $id = $change['value']['metadata']['phone_number_id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids[$id] = true;
            }
        }
    }

    return array_map('strval', array_keys($ids));
}

/**
 * WhatsApp-config för varje aktiv kund som har ett phone_number_id. phone_number_id ligger krypterat i tenant_secrets,
 * så kunderna läses en och en (flow_tenant_enter byter kund och nollställer cachar). Test kan injicera
 * $GLOBALS['_FLOW_WHATSAPP_TEST_TENANT_CONFIGS'] (tenant => config).
 *
 * @return array<int, array<string, mixed>>
 */
function flow_whatsapp_tenant_configs(): array
{
    if (isset($GLOBALS['_FLOW_WHATSAPP_TEST_TENANT_CONFIGS']) && is_array($GLOBALS['_FLOW_WHATSAPP_TEST_TENANT_CONFIGS'])) {
        return $GLOBALS['_FLOW_WHATSAPP_TEST_TENANT_CONFIGS'];
    }
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_tenant_enter')) {
        return [];
    }
    require_once dirname(__DIR__) . '/tenants/TenantsRepository.php';
    $out = [];
    $ids = (new FlowTenantsRepository($pdo))->activeTenantIds(true);
    foreach ($ids !== [] ? $ids : [flow_tenant_param()] as $tid) { // inga tenant-rader ännu: den enda kunden
        $cfg = flow_tenant_enter($tid, static fn (): array => flow_whatsapp_config());
        if (((string) ($cfg['phone_number_id'] ?? '')) !== '') {
            $out[$tid] = $cfg;
        }
    }

    return $out;
}

/**
 * Kunden som äger phone_number_id, annars null. Två kunder med samma id är tvetydigt och ger också null
 * (aldrig gissning mellan kunder).
 *
 * @param array<int, array<string, mixed>> $configs
 */
function flow_whatsapp_tenant_for_phone_id(string $phoneId, array $configs): ?int
{
    $hit = null;
    foreach ($configs as $tid => $cfg) {
        if ($phoneId !== '' && hash_equals((string) ($cfg['phone_number_id'] ?? ''), $phoneId)) {
            if ($hit !== null) {
                return null;
            }
            $hit = (int) $tid;
        }
    }

    return $hit;
}

/**
 * Routar en payload: phone_number_id → kund, och signaturen prövas mot just den kundens app_secret.
 * Null vid allt som inte går att verifiera (inget phone_number_id, okänt id, fel signatur): anroparen svarar samma 401
 * för alla fall, så ingen kan se vilka phone_number_id som finns.
 *
 * @param array<int, array<string, mixed>> $configs
 * @return list<int>|null kunder som ska behandla payloaden
 */
function flow_whatsapp_route_payload(array $payload, string $rawBody, string $signatureHeader, array $configs): ?array
{
    $phoneIds = flow_whatsapp_payload_phone_ids($payload);
    if ($phoneIds === []) {
        return null;
    }
    $tenants = [];
    foreach ($phoneIds as $pid) {
        // Bara kunder vars app_secret verifierar räknas: en kund som sparar en annans phone_number_id kan då inte
        // göra id:t tvetydigt och stänga av den andras webhook. Fler än en verifierad kund är fortfarande tvetydigt.
        $verified = array_filter($configs, static fn (array $cfg): bool => flow_whatsapp_tenant_for_phone_id($pid, [$cfg]) !== null
            && flow_whatsapp_signature_ok($rawBody, $signatureHeader, (string) ($cfg['app_secret'] ?? '')));
        if (count($verified) !== 1) {
            return null;
        }
        $tenants[(int) array_key_first($verified)] = true;
    }

    return array_keys($tenants);
}

// ---- Webhook challenge (GET) ----

function flow_whatsapp_handle_challenge(string $mode, string $token, string $challenge): ?string
{
    if ($mode !== 'subscribe') {
        return null;
    }
    $ours = flow_whatsapp_verify_token();
    if ($ours === '' || !hash_equals($ours, $token)) {
        return null;
    }

    return $challenge;
}

// ---- Telefonnormalisering ----

/** WhatsApp-nummer (internationellt, utan +) till E.164. */
function flow_whatsapp_normalize_phone(string $waNumber): string
{
    $d = preg_replace('/\D+/', '', $waNumber) ?? '';
    if ($d === '') {
        return '';
    }

    return '+' . $d;
}

// ---- 24-timmarsfönster ----

function flow_whatsapp_session_open(string $lastCustomerMessageAt): bool
{
    if ($lastCustomerMessageAt === '') {
        return false;
    }
    $ts = strtotime($lastCustomerMessageAt);
    if ($ts === false) {
        return false;
    }

    return (time() - $ts) < 86400;
}

// ---- Parsning av inkommande webhook-payload ----

/**
 * @return list<array{type: string, tenant_phone_id: string, from: string, wa_message_id: string, timestamp: int, body: string, name: string}>
 */
function flow_whatsapp_parse_messages(array $payload): array
{
    $out = [];
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            $value = $change['value'] ?? [];
            if (($value['messaging_product'] ?? '') !== 'whatsapp') {
                continue;
            }
            $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
            foreach ($value['messages'] ?? [] as $msg) {
                $type = (string) ($msg['type'] ?? '');
                $body = $type === 'text' ? (string) ($msg['text']['body'] ?? '') : '[' . $type . ']';
                $name = '';
                $from = (string) ($msg['from'] ?? '');
                foreach ($value['contacts'] ?? [] as $ct) {
                    if (($ct['wa_id'] ?? '') === $from) {
                        $name = (string) ($ct['profile']['name'] ?? '');
                    }
                }
                $out[] = [
                    'type' => $type,
                    'tenant_phone_id' => $phoneId,
                    'from' => $from,
                    'wa_message_id' => (string) ($msg['id'] ?? ''),
                    'timestamp' => (int) ($msg['timestamp'] ?? 0),
                    'body' => $body,
                    'name' => $name,
                ];
            }
        }
    }

    return $out;
}

/**
 * @return list<array{tenant_phone_id: string, wa_message_id: string, status: string, timestamp: int, recipient_id: string, errors: list<array{code: int, title: string}>}>
 */
function flow_whatsapp_parse_statuses(array $payload): array
{
    $out = [];
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            $value = $change['value'] ?? [];
            if (($value['messaging_product'] ?? '') !== 'whatsapp') {
                continue;
            }
            $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
            foreach ($value['statuses'] ?? [] as $st) {
                $errors = [];
                foreach ($st['errors'] ?? [] as $e) {
                    $errors[] = ['code' => (int) ($e['code'] ?? 0), 'title' => (string) ($e['title'] ?? '')];
                }
                $out[] = [
                    'tenant_phone_id' => $phoneId,
                    'wa_message_id' => (string) ($st['id'] ?? ''),
                    'status' => (string) ($st['status'] ?? ''),
                    'timestamp' => (int) ($st['timestamp'] ?? 0),
                    'recipient_id' => (string) ($st['recipient_id'] ?? ''),
                    'errors' => $errors,
                ];
            }
        }
    }

    return $out;
}

// ---- Inkorg-intag (WhatsApp → Inkorg) ----

function flow_whatsapp_ingest_message(array $msg): array
{
    if (!function_exists('flow_inkorg_ingest')) {
        return ['ok' => false, 'error' => 'inkorg saknas'];
    }
    $phone = flow_whatsapp_normalize_phone($msg['from']);
    $ts = $msg['timestamp'] > 0 ? date('c', $msg['timestamp']) : date('c');

    return flow_inkorg_ingest([
        'message_id' => 'whatsapp-' . $msg['wa_message_id'],
        'from' => $phone,
        'from_name' => $msg['name'],
        'to' => '',
        'subject' => 'WhatsApp',
        'body_text' => $msg['body'],
        'received_at' => $ts,
        'source' => 'whatsapp',
        'headers' => [
            'X-WhatsApp-Message-Id' => $msg['wa_message_id'],
            'X-WhatsApp-From' => $msg['from'],
            'X-WhatsApp-Type' => $msg['type'],
        ],
    ]);
}

// ---- Kontaktmatchning ----

function flow_whatsapp_match_contact(string $waNumber): ?array
{
    $phone = flow_whatsapp_normalize_phone($waNumber);
    if ($phone === '') {
        return null;
    }
    if (!class_exists('ContactRepository')) {
        return null;
    }
    try {
        $pdo = flow_store()->pdo();
        $repo = new ContactRepository($pdo);
        $hits = $repo->selectByOwnerPhone([$phone]);

        return $hits[0] ?? null;
    } catch (Throwable) {
        return null;
    }
}

// ---- Schema ----

function flow_whatsapp_ensure_tables(PDO $pdo): void
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $auto = $driver === 'mysql' ? 'INT AUTO_INCREMENT' : 'INTEGER';
    $ts = $driver === 'mysql' ? 'DATETIME' : 'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_messages (
        id {$auto} PRIMARY KEY,
        tenant_id INT NOT NULL,
        wa_message_id VARCHAR(128) NOT NULL,
        phone VARCHAR(32) NOT NULL,
        direction VARCHAR(8) NOT NULL,
        body TEXT NOT NULL,
        template_name VARCHAR(128) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT 'sent',
        thread_id VARCHAR(32) NOT NULL DEFAULT '',
        created_at {$ts} NOT NULL,
        UNIQUE(tenant_id, wa_message_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_conversations (
        id {$auto} PRIMARY KEY,
        tenant_id INT NOT NULL,
        phone VARCHAR(32) NOT NULL,
        last_customer_message_at {$ts} NULL,
        thread_id VARCHAR(32) NOT NULL DEFAULT '',
        contact_id INT NULL,
        UNIQUE(tenant_id, phone)
    )");
}

// ---- Spara inkommande ----

function flow_whatsapp_store_inbound(PDO $pdo, int $tenantId, array $msg): void
{
    $phone = flow_whatsapp_normalize_phone($msg['from']);
    $ts = $msg['timestamp'] > 0 ? date('Y-m-d H:i:s', $msg['timestamp']) : date('Y-m-d H:i:s');
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('INSERT IGNORE INTO whatsapp_messages (tenant_id, wa_message_id, phone, direction, body, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$tenantId, $msg['wa_message_id'], $phone, 'in', $msg['body'], $ts]);

        $stmt = $pdo->prepare('INSERT INTO whatsapp_conversations (tenant_id, phone, last_customer_message_at) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE last_customer_message_at = VALUES(last_customer_message_at)');
        $stmt->execute([$tenantId, $phone, $ts]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO whatsapp_messages (tenant_id, wa_message_id, phone, direction, body, created_at) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT (tenant_id, wa_message_id) DO NOTHING');
        $stmt->execute([$tenantId, $msg['wa_message_id'], $phone, 'in', $msg['body'], $ts]);

        $stmt = $pdo->prepare('INSERT INTO whatsapp_conversations (tenant_id, phone, last_customer_message_at) VALUES (?, ?, ?)
            ON CONFLICT (tenant_id, phone) DO UPDATE SET last_customer_message_at = excluded.last_customer_message_at');
        $stmt->execute([$tenantId, $phone, $ts]);
    }
}

// ---- Uppdatera leveransstatus ----

function flow_whatsapp_update_status(PDO $pdo, int $tenantId, string $waMessageId, string $status): void
{
    // Meta levererar statusar i oordning: ett försenat 'delivered' får aldrig skriva över 'read'.
    $rank = ['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];
    if (!isset($rank[$status])) {
        return;
    }
    $blocked = array_keys(array_filter($rank, static fn (int $r): bool => $r >= $rank[$status]));
    $in = implode(',', array_fill(0, count($blocked), '?'));
    $sql = "UPDATE whatsapp_messages SET status = ? WHERE tenant_id = ? AND wa_message_id = ? AND status NOT IN ({$in})"; // bara ?-platshållare
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$status, $tenantId, $waMessageId], $blocked));
}
