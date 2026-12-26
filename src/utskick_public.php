<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_token.php';
require_once __DIR__ . '/utskick_suppress.php';
require_once __DIR__ . '/utskick_events.php';
require_once __DIR__ . '/utskick_render.php';
require_once __DIR__ . '/powered_by.php';

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_unsub(string $method, string $token, array $post, string $rawBody): array
{
    $opened = flow_utskick_token_open($token);
    if ($opened === null || $opened['purpose'] !== 'unsub' || $opened['email'] === '') {
        return flow_utskick_public_html(400, 'Länken är ogiltig.', '<p>Länken är ogiltig.</p>', 'avreg');
    }
    // Bindning till kunden som skickade brevet: extra är '' (äldre länk, gäller som förut) eller 't<id>'. Extra ingår i HMAC.
    $extra = (string) $opened['extra'];
    $bound = null;
    if ($extra !== '') {
        if (preg_match('/^t([1-9]\d{0,8})$/', $extra, $m) !== 1) {
            return flow_utskick_public_html(400, 'Länken är ogiltig.', '<p>Länken är ogiltig.</p>', 'avreg');
        }
        $bound = (int) $m[1];
    }
    if ($bound !== null && $bound !== flow_tenant_param()) {
        // Värden avgör kunden. På en delad värd utan inloggning är valet preliminärt och får inte avvisa en giltig länk:
        // då körs spärren som den bundna kunden, och länken prövas på nytt med den kundens nyckel.
        $definitive = empty($GLOBALS['_FLOW_TENANT_PRELIM']) && empty($GLOBALS['_FLOW_TENANT_SHARED']);
        if ($definitive || !function_exists('flow_tenant_enter')) {
            return flow_utskick_public_html(400, 'Länken är ogiltig.', '<p>Länken är ogiltig.</p>', 'avreg');
        }

        return flow_tenant_enter($bound, static function () use ($method, $token, $post, $rawBody, $bound): array {
            if (function_exists('flow_auth_data')) {
                flow_auth_data(true);
            }
            $again = flow_utskick_token_open($token);
            if ($again === null || $again['purpose'] !== 'unsub' || (string) $again['extra'] !== 't' . $bound || flow_tenant_param() !== $bound) {
                return flow_utskick_public_html(400, 'Länken är ogiltig.', '<p>Länken är ogiltig.</p>', 'avreg');
            }

            return flow_utskick_public_unsub_apply($again, $method, $post, $rawBody);
        });
    }

    return flow_utskick_public_unsub_apply($opened, $method, $post, $rawBody);
}

/**
 * @param array{purpose:string,campaign_id:int,recipient_id:int,email:string,extra:string,exp:int} $opened
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_unsub_apply(array $opened, string $method, array $post, string $rawBody): array
{
    $email = $opened['email'];
    $campaignId = $opened['campaign_id'];
    $oneClick = trim($rawBody) === 'List-Unsubscribe=One-Click' || (($post['List-Unsubscribe'] ?? '') === 'One-Click');
    if (strtoupper($method) === 'POST' && $oneClick) {
        flow_utskick_suppress($email, 'unsub', $campaignId > 0 ? $campaignId : null, 'one-click');
        flow_utskick_public_note($campaignId, $opened['recipient_id'], $email, 'unsubscribe');

        return [
            'code' => 200,
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            'body' => 'ok',
        ];
    }
    if (strtoupper($method) === 'POST' && (string) ($post['op'] ?? '') === 'confirm') {
        flow_utskick_suppress($email, 'unsub', $campaignId > 0 ? $campaignId : null, 'page');
        flow_utskick_public_note($campaignId, $opened['recipient_id'], $email, 'unsubscribe');

        return flow_utskick_public_html(200, 'Avregistrerad', '<p>Du är avregistrerad. Adressen får inga fler utskick från den här listan.</p>', 'avreg-klar');
    }
    if (strtoupper($method) === 'POST' && (string) ($post['op'] ?? '') === 'resubscribe') {
        $result = flow_utskick_resubscribe($email);
        if ($result === 'kept') {
            return flow_utskick_public_html(200, 'Spärrad', '<p>Adressen är spärrad och kan inte återöppnas här.</p>', 'avreg-klar');
        }
        if ($result === 'unsub') {
            return flow_utskick_public_html(200, 'Återöppnad', '<p>Du får utskick igen.</p>', 'avreg-klar');
        }

        return flow_utskick_public_html(200, 'Ingen spärr', '<p>Adressen var inte avregistrerad.</p>', 'avreg-klar');
    }
    $safe = htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = '<p>Vill du avregistrera <strong>' . $safe . '</strong>?</p>'
        . '<form method="post"><input type="hidden" name="op" value="confirm"><button class="btn" type="submit">Avregistrera</button></form>'
        . '<form method="post"><input type="hidden" name="op" value="resubscribe"><button class="btn" type="submit">Jag vill ha utskick igen</button></form>';

    return flow_utskick_public_html(200, 'Avregistrera', $body, 'avreg');
}

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_click(string $token): array
{
    $opened = flow_utskick_token_open($token);
    if ($opened === null || $opened['purpose'] !== 'click') {
        return flow_utskick_public_html(400, 'Ogiltig länk', '<p>Länken är ogiltig.</p>', 'klick');
    }
    $index = (int) $opened['extra'];
    if ((string) $index !== $opened['extra'] && $opened['extra'] !== '0') {
        return flow_utskick_public_html(400, 'Ogiltig länk', '<p>Länken finns inte.</p>', 'klick');
    }
    $target = flow_utskick_public_link($opened['campaign_id'], $index);
    if ($target === '') {
        return flow_utskick_public_html(400, 'Ogiltig länk', '<p>Länken finns inte.</p>', 'klick');
    }
    flow_utskick_public_click_store($opened, $index);

    return [
        'code' => 302,
        'headers' => ['Location' => $target, 'Cache-Control' => 'no-store'],
        'body' => '',
    ];
}

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_pixel(string $token): array
{
    $opened = flow_utskick_token_open($token);
    if ($opened !== null && $opened['purpose'] === 'open' && $opened['recipient_id'] > 0) {
        flow_utskick_public_open_store($opened);
    }

    return [
        'code' => 200,
        'headers' => [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ],
        'body' => flow_utskick_pixel_gif(),
    ];
}

/**
 * Leverantörernas signeringsnycklar är flows. Med brytaren på tas webhooken bara emot när tenant är 1 (värdnamnet, eller
 * plattformens delade värd utan kundtoken). shortcut: ingen kundegen leverantörsnyckel än, byggs med tenant_secrets (fas 6 punkt 1).
 *
 * @throws Throwable när butiken inte går att öppna (anroparen svarar 503, inte 404)
 */
function flow_utskick_public_webhook_tenant(): int
{
    flow_boot_store();
    require_once __DIR__ . '/tenant.php';

    return flow_tenant_id();
}

/**
 * @param array{headers?:array<string,string>,body?:string} $request
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_webhook(array $request): array
{
    require_once __DIR__ . '/mail_transport/factory.php';
    $provider = strtolower(trim((string) ($request['provider'] ?? '')));
    if ($provider === '') {
        $provider = 'postmark';
    }
    if (!in_array($provider, ['postmark', 'ses', 'sendora', 'mailjet'], true)) {
        return [
            'code' => 404,
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            'body' => 'nej',
        ];
    }
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        try {
            $tenant = flow_utskick_public_webhook_tenant();
        } catch (Throwable $e) {
            error_log('utskick webhook: butiken kunde inte öppnas: ' . get_class($e));
            // Tillfälligt fel: leverantören försöker igen. 404 är bara för annan tenant än 1.
            return [
                'code' => 503,
                'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'Retry-After' => '30'],
                'body' => 'försök igen',
            ];
        }
        if ($tenant !== 1) {
            return [
                'code' => 404,
                'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
                'body' => 'nej',
            ];
        }
    }
    $hook = flow_mail_webhook($provider);
    if ($hook === null || !$hook->verify($request)) {
        return [
            'code' => 401,
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            'body' => 'nej',
        ];
    }
    $payload = json_decode((string) ($request['body'] ?? ''), true);
    if (!is_array($payload)) {
        return [
            'code' => 400,
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8'],
            'body' => 'fel',
        ];
    }
    if ($provider === 'ses') {
        $snsType = (string) ($payload['Type'] ?? '');
        if ($snsType === 'SubscriptionConfirmation') {
            $url = (string) ($payload['SubscribeURL'] ?? '');
            if (!function_exists('flow_ses_subscribe_url_ok') || !flow_ses_subscribe_url_ok($url)) {
                return [
                    'code' => 400,
                    'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
                    'body' => 'fel',
                ];
            }
            flow_ses_confirm_subscription($payload);

            return [
                'code' => 200,
                'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
                'body' => '{"ok":true,"n":0}',
            ];
        }
        if ($snsType === 'UnsubscribeConfirmation') {
            return [
                'code' => 200,
                'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
                'body' => '{"ok":true,"n":0}',
            ];
        }
    }
    $events = $hook->normalize($payload);
    $n = 0;
    if (function_exists('flow_store')) {
        try {
            $pdo = flow_store()->pdo();
            if (function_exists('flow_ensure_utskick_tables')) {
                flow_ensure_utskick_tables($pdo, flow_utskick_driver_name($pdo));
            }
            foreach ($events as $event) {
                flow_utskick_ingest_event($pdo, $event);
                $n++;
                $cid = (int) ($event['campaign_id'] ?? 0);
                if ($cid > 0) {
                    require_once __DIR__ . '/utskick_queue.php';
                    if (flow_utskick_should_stop($pdo, $cid)) {
                        flow_utskick_stop_campaign($pdo, $cid, 'troskel');
                    }
                }
            }
        } catch (Throwable) {
            // 503 gör att leverantören försöker igen. Händelserna är idempotenta, så det är ofarligt.
            return [
                'code' => 503,
                'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'Retry-After' => '30'],
                'body' => 'försök igen',
            ];
        }
    }

    return [
        'code' => 200,
        'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        'body' => '{"ok":true,"n":' . $n . '}',
    ];
}

/** @param array{code:int,headers:array<string,string>,body:string} $result */
function flow_utskick_public_emit(array $result): void
{
    if (!empty($GLOBALS['FLOW_UTSKICK_CAPTURE'])) {
        $GLOBALS['FLOW_UTSKICK_CAPTURED'] = $result;

        return;
    }
    http_response_code($result['code']);
    foreach ($result['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $result['body'];
    exit;
}

function flow_utskick_public_link(int $campaignId, int $index): string
{
    if ($campaignId <= 0 || $index < 0 || !function_exists('flow_store')) {
        return '';
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = $pdo->prepare('SELECT links_json FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $campaignId]);
        $raw = $stmt->fetchColumn();
    } catch (Throwable) {
        return '';
    }
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    $links = json_decode($raw, true);
    if (!is_array($links) || !isset($links[$index]) || !is_string($links[$index])) {
        return '';
    }
    $url = $links[$index];
    if (preg_match('#^https://#i', $url) !== 1 || preg_match('/[\s<>"\']/', $url) === 1) {
        return '';
    }

    return $url;
}

/** @param array{purpose:string,campaign_id:int,recipient_id:int,email:string,extra:string,exp:int} $opened */
function flow_utskick_public_click_store(array $opened, int $index): void
{
    if (!function_exists('flow_store') || $opened['recipient_id'] <= 0) {
        return;
    }
    try {
        $pdo = flow_store()->pdo();
        $now = flow_utskick_now();
        $pdo->prepare('UPDATE newsletter_recipients SET click_count = click_count + 1, updated_at = ? WHERE tenant_id = ? AND id = ?')
            ->execute([$now, flow_tenant_param(), $opened['recipient_id']]);
        flow_utskick_event($pdo, $opened['campaign_id'], $opened['recipient_id'], $opened['email'], 'click', $index, '', '');
    } catch (Throwable) {
    }
}

/** @param array{purpose:string,campaign_id:int,recipient_id:int,email:string,extra:string,exp:int} $opened */
function flow_utskick_public_open_store(array $opened): void
{
    if (!function_exists('flow_store')) {
        return;
    }
    try {
        $pdo = flow_store()->pdo();
        $now = flow_utskick_now();
        $pdo->prepare(
            'UPDATE newsletter_recipients
             SET open_count = open_count + 1,
                 first_open_at = CASE WHEN first_open_at IS NULL OR first_open_at = \'\' THEN ? ELSE first_open_at END,
                 updated_at = ?
             WHERE tenant_id = ? AND id = ?'
        )->execute([$now, $now, flow_tenant_param(), $opened['recipient_id']]);
        flow_utskick_event($pdo, $opened['campaign_id'], $opened['recipient_id'], $opened['email'], 'open', null, '', '');
    } catch (Throwable) {
    }
}

function flow_utskick_public_note(int $campaignId, int $recipientId, string $email, string $type): void
{
    if (!function_exists('flow_store')) {
        return;
    }
    try {
        $pdo = flow_store()->pdo();
        flow_utskick_event($pdo, $campaignId, $recipientId, $email, $type, null, '', '');
        if ($recipientId > 0) {
            $pdo->prepare("UPDATE newsletter_recipients SET status = 'suppressed', updated_at = ? WHERE tenant_id = ? AND id = ?")
                ->execute([flow_utskick_now(), flow_tenant_param(), $recipientId]);
        }
    } catch (Throwable) {
    }
}

/**
 * @return array{code:int,headers:array<string,string>,body:string}
 */
function flow_utskick_public_html(int $code, string $title, string $inner, string $view): array
{
    $titleSafe = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $titleSafe . '</title>'
        . '<style>body{margin:0;background:#f4f1ea;color:#1c1915;font-family:Georgia,serif;}main{max-width:32rem;margin:2rem auto;padding:1.25rem;background:#fff;border:1px solid #e4ddd0;border-radius:16px;}button{min-height:44px;padding:0 16px;margin:8px 8px 0 0;background:#1f4d3a;color:#fff;border:0;border-radius:8px;font-size:16px;}h1{font-size:1.4rem;}.flow-powered{margin:0 0 2rem;text-align:center;font-size:12px;}.flow-powered a{color:#6b6357;text-decoration:none;}.flow-powered a:hover,.flow-powered a:focus{text-decoration:underline;}</style>'
        . '</head><body><main data-view="' . htmlspecialchars($view, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><h1>' . $titleSafe . '</h1>' . $inner . '</main>' . flow_powered_by_footer_html() . '</body></html>';

    return [
        'code' => $code,
        'headers' => ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
        'body' => $html,
    ];
}
