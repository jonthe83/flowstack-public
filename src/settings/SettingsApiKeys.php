<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Inställningar → API-nycklar (REST-API /api/v1 och MCP /api/mcp). Inloggad användare skapar, ser, återkallar och tar bort
 * sina egna nycklar. Admin ser, återkallar och tar bort alla nycklar i den egna kunden, aldrig i en annan.
 * Klartextnyckeln visas en gång i en modal direkt efter att den skapats.
 */

require_once dirname(__DIR__) . '/api/api_keys.php';

/** Kontots id (auth_users.id) för den inloggade i den här kunden, eller null (gammal delad kod, sfa-session, öppna demon). */
function flow_api_keys_current_user_id(): ?int
{
    if (function_exists('flow_demo_open_active') && flow_demo_open_active()) {
        return null; // öppna demon: ingen besökare får skapa nycklar
    }
    $fp = function_exists('flow_auth_user_fingerprint') ? flow_auth_user_fingerprint() : null;
    $repo = function_exists('flow_pwlogin_repo') ? flow_pwlogin_repo() : null;
    if ($fp === null || $repo === null) {
        return null;
    }
    try {
        $acct = $repo->accountByFingerprint(flow_tenant_param(), $fp);
    } catch (Throwable) {
        return null;
    }

    return is_array($acct) && $acct['id'] > 0 ? $acct['id'] : null;
}

/**
 * Aktuell publik bas-URL för denna Flowstack-installation/kund (aldrig hårdkodad till en viss kund).
 */
function flow_api_keys_public_base(): string
{
    if (!function_exists('flow_public_base_for_host')) {
        require_once dirname(__DIR__) . '/public_host.php';
    }
    if (function_exists('tenant_base_url') && function_exists('flow_public_url')) {
        $base = rtrim(tenant_base_url(flow_tenant_param()), '/');
        if ($base !== '' && !str_contains($base, 'flowstack.example.test')) {
            return $base;
        }
    }

    return rtrim(flow_public_base_for_host((string) ($_SERVER['HTTP_HOST'] ?? ''), 'https://app.example.com'), '/');
}

/**
 * Färdiga instruktioner att klistra in i en AI (Grok, Claude, ChatGPT m.fl.). Innehåller aldrig någon riktig API-nyckel.
 */
function flow_api_keys_ai_instructions(string $baseUrl): string
{
    $base = rtrim($baseUrl, '/');
    $mcpUrl = $base . '/api/mcp';
    $restUrl = $base . '/api/v1';
    $healthUrl = $restUrl . '/health';

    return implode("\n", [
        'Koppla upp dig mot mitt Flowstack-konto via MCP eller REST-API.',
        '',
        '1. MCP-server (rekommenderat, HTTP / Streamable HTTP):',
        '- URL: ' . $mcpUrl,
        '- Autentisering: HTTP-header "Authorization: Bearer <DIN_API_NYCKEL>"',
        '',
        '2. REST-API (alternativ till MCP):',
        '- Bas-URL: ' . $restUrl,
        '- Autentisering: HTTP-header "Authorization: Bearer <DIN_API_NYCKEL>"',
        '- Hälsokoll (utan nyckel): GET ' . $healthUrl,
        '',
        '3. Tillgängliga resurser och behörigheter:',
        '- Kontakter, Inkorg, Påminnelser, Ordrar, Kalender, E-signering och Utskick.',
        '- Behörigheten "read" ger läsrättigheter; "write" tillåter att skapa/uppdatera (t.ex. anteckningar, status, kontakter, påminnelser och kalenderbokningar) och att skapa utkast för e-signering och utskick.',
        '- Skicka: e-signering (esign_send) och utskick (mailings_send) kan skickas via API:t med "write", men bara när du uttryckligen ber om det. Utskick kräver bekräftelsen "SKICKA" och följer samma spärrar som i appen.',
        '- Swish, Fortnox, SMS och Inställningar exponeras inte via API:t.',
        '',
        '4. Exempelkonfiguration (byt ut <DIN_API_NYCKEL> mot din nyckel):',
        '',
        'Claude Code CLI:',
        'claude mcp add --transport http flowstack ' . $mcpUrl . ' \\',
        '  --header "Authorization: Bearer <DIN_API_NYCKEL>"',
        '',
        'JSON (.mcp.json):',
        '{',
        '  "mcpServers": {',
        '    "flowstack": {',
        '      "type": "http",',
        '      "url": "' . $mcpUrl . '",',
        '      "headers": {',
        '        "Authorization": "Bearer <DIN_API_NYCKEL>"',
        '      }',
        '    }',
        '  }',
        '}',
    ]);
}

/**
 * Skapa, återkalla eller ta bort. Returnerar kvittotexten. En nyss skapad klartextnyckel läggs i $GLOBALS['_FLOW_API_NEW_KEY']
 * för sidan som ritas direkt efter (aldrig i en omdirigering, aldrig i URL, aldrig lagrad).
 *
 * @param array<string, mixed> $post
 */
function flow_settings_api_key_action(array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    $userId = flow_api_keys_current_user_id();
    if ($userId === null) {
        return 'API-nycklar kräver ett inloggat konto med e-post och lösenord.';
    }
    $tenant = flow_tenant_param();
    $action = (string) ($post['action'] ?? '');
    try {
        if ($action === 'installningar.api_key_create') {
            $scopes = is_array($post['scopes'] ?? null) ? array_values(array_map('strval', $post['scopes'])) : [];
            $res = flow_api_key_create($tenant, $userId, (string) ($post['label'] ?? ''), $scopes, (string) ($post['expires'] ?? ''));
            if (!$res['ok']) {
                return $res['error'];
            }
            $GLOBALS['_FLOW_API_NEW_KEY'] = $res['key'];

            return 'Nyckeln är skapad. Kopiera den nu: den visas inte igen.';
        }
        if ($action === 'installningar.api_key_revoke') {
            $keyId = (int) ($post['key_id'] ?? 0);
            // Admin: valfri nyckel i den egna kunden. Annars bara den egna. Kunden filtreras alltid i repositoryt.
            return flow_api_key_revoke($tenant, $keyId, $admin ? null : $userId) ? 'Nyckeln är återkallad.' : 'Nyckeln hittades inte.';
        }
        if ($action === 'installningar.api_key_delete') {
            $keyId = (int) ($post['key_id'] ?? 0);
            // Admin: valfri nyckel i den egna kunden. Annars bara den egna. Kunden filtreras alltid i repositoryt.
            return flow_api_key_delete($tenant, $keyId, $admin ? null : $userId) ? 'Nyckeln är borttagen.' : 'Nyckeln hittades inte.';
        }
    } catch (Throwable $e) {
        error_log('settings: api-nycklar: ' . get_class($e));

        return 'Kunde inte spara. Försök igen om en stund.';
    }

    return 'Okänd åtgärd.';
}

/** Popup/modal som visar hela den nyskapade nyckeln en gång. Stängs bara via knappen (aldrig klick på bakgrund). */
function flow_api_keys_new_key_modal_html(string $rawKey): string
{
    return '<div class="api-key-modal-bg" id="api-key-modal" role="dialog" aria-modal="true" aria-labelledby="api-key-modal-title">'
        . '<div class="api-key-modal">'
        . '<h3 id="api-key-modal-title">Ny API-nyckel skapad</h3>'
        . '<p class="api-key-modal-warn">Spara nyckeln nu — den visas bara den här gången och kan inte hämtas igen.</p>'
        . '<textarea id="api-key-new" class="api-key-modal-field" readonly rows="2" autocomplete="off" spellcheck="false" aria-label="Ny API-nyckel">' . e($rawKey) . '</textarea>'
        . '<div class="api-key-modal-actions">'
        . '<button class="btn btn-primary" type="button" id="api-key-copy-btn" data-copy-target="api-key-new" data-copy-label="Kopiera nyckel">Kopiera nyckel</button>'
        . '<span class="api-key-copy-status" id="api-key-copy-status" role="status" aria-live="polite"></span>'
        . '<button class="btn" type="button" id="api-key-modal-close">Jag har sparat nyckeln</button>'
        . '</div>'
        . '</div></div>';
}

/** Popup/modal med färdiga AI-instruktioner för MCP + REST-API (innehåller aldrig någon hemlig nyckel). */
function flow_api_keys_ai_modal_html(string $baseUrl): string
{
    $text = flow_api_keys_ai_instructions($baseUrl);

    return '<div class="api-key-modal-bg" id="api-key-ai-modal" role="dialog" aria-modal="true" aria-labelledby="api-key-ai-modal-title" hidden>'
        . '<div class="api-key-modal api-key-modal-wide">'
        . '<h3 id="api-key-ai-modal-title">Instruktioner för AI</h3>'
        . '<p class="api-key-modal-warn">Klistra in instruktionerna nedan i t.ex. Grok, Claude eller ChatGPT och byt ut <code>&lt;DIN_API_NYCKEL&gt;</code> mot din nyckel.</p>'
        . '<textarea id="api-key-ai-text" class="api-key-modal-field api-key-ai-field" readonly rows="15" spellcheck="false" aria-label="Instruktioner för AI">' . e($text) . '</textarea>'
        . '<div class="api-key-modal-actions">'
        . '<button class="btn btn-primary" type="button" id="api-key-ai-copy-btn" data-copy-target="api-key-ai-text" data-copy-label="Kopiera instruktioner">Kopiera instruktioner</button>'
        . '<span class="api-key-copy-status" id="api-key-ai-copy-status" role="status" aria-live="polite"></span>'
        . '<button class="btn" type="button" id="api-key-ai-close">Stäng</button>'
        . '</div>'
        . '</div></div>';
}

/** Litet klient-skript för kopiering (Clipboard API + fallback) och modalerna på API-nycklar-kortet. */
function flow_api_keys_script_html(): string
{
    return '<script>(function(){'
        . 'function copyField(btn,statusEl){'
        . 'var el=document.getElementById(btn.getAttribute("data-copy-target")||"");if(!el)return;'
        . 'var val=el.value||el.textContent||"";'
        . 'function ok(){var orig=btn.getAttribute("data-copy-label")||btn.textContent;btn.textContent="Kopierad!";if(statusEl)statusEl.textContent="Kopierad till urklipp";setTimeout(function(){btn.textContent=orig;if(statusEl)statusEl.textContent="";},2500);}'
        . 'function fallback(){el.focus();el.select();try{if(document.execCommand("copy"))ok();}catch(e){}}'
        . 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(val).then(ok,fallback);}else{fallback();}'
        . '}'
        . 'var cBtn=document.getElementById("api-key-copy-btn");'
        . 'if(cBtn){cBtn.addEventListener("click",function(){copyField(cBtn,document.getElementById("api-key-copy-status"));});}'
        . 'var newField=document.getElementById("api-key-new");'
        . 'if(newField){newField.addEventListener("click",function(){newField.select();});}'
        . 'var closeNew=document.getElementById("api-key-modal-close");'
        . 'if(closeNew){closeNew.addEventListener("click",function(){var m=document.getElementById("api-key-modal");if(m)m.remove();});}'
        . 'var aiBtn=document.getElementById("api-key-ai-help-btn");'
        . 'var aiModal=document.getElementById("api-key-ai-modal");'
        . 'var aiClose=document.getElementById("api-key-ai-close");'
        . 'var aiCopy=document.getElementById("api-key-ai-copy-btn");'
        . 'if(aiBtn&&aiModal){aiBtn.addEventListener("click",function(){aiModal.hidden=false;});}'
        . 'if(aiClose&&aiModal){aiClose.addEventListener("click",function(){aiModal.hidden=true;});}'
        . 'if(aiModal){aiModal.addEventListener("click",function(ev){if(ev.target===aiModal)aiModal.hidden=true;});}'
        . 'if(aiCopy){aiCopy.addEventListener("click",function(){copyField(aiCopy,document.getElementById("api-key-ai-copy-status"));});}'
        . 'document.addEventListener("keydown",function(ev){if(ev.key==="Escape"&&aiModal&&!aiModal.hidden)aiModal.hidden=true;});'
        . '})();</script>';
}

/** Kortet «API-nycklar». $admin ser hela kundens nycklar, annars bara de egna. */
function flow_api_keys_card_html(bool $admin): string
{
    $userId = flow_api_keys_current_user_id();
    $h = '<section class="u-card" id="api-nycklar"><h2>API-nycklar</h2>'
        . '<p class="u-lead">Personliga nycklar för REST-API:t (<code>/api/v1</code>), för bottar och externa system som ska arbeta som du. '
        . 'Skicka nyckeln som <code>Authorization: Bearer &lt;nyckel&gt;</code>. Nyckeln visas bara en gång när den skapas. '
        . 'E-signering och utskick kan skickas via API:t med write-nyckel. Swish, Fortnox och Inställningar går inte att nå via API:t.</p>';
    $new = $GLOBALS['_FLOW_API_NEW_KEY'] ?? null;
    unset($GLOBALS['_FLOW_API_NEW_KEY']);
    if (is_string($new) && $new !== '') {
        $h .= flow_api_keys_new_key_modal_html($new);
    }
    if ($userId === null) {
        return $h . '<p class="u-lead">API-nycklar kräver ett inloggat konto med e-post och lösenord.</p></section>';
    }
    $action = e(flow_url('index.php?p=installningar')) . '#api-nycklar';
    $h .= '<div class="api-keys-toolbar">'
        . '<button class="btn" type="button" id="api-key-ai-help-btn">Instruktioner för AI</button>'
        . '</div>';
    $h .= '<form method="post" action="' . $action . '" class="u-field api-key-form">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="installningar.api_key_create">'
        . '<label class="u-field">Etikett <input type="text" name="label" maxlength="120" required placeholder="till exempel Bot Inkorg"></label> '
        . '<fieldset class="u-field"><legend>Behörighet</legend>'
        . '<label><input type="checkbox" name="scopes[]" value="read" checked> read (läsa)</label> '
        . '<label><input type="checkbox" name="scopes[]" value="write"> write (skriva)</label></fieldset> '
        . '<label class="u-field">Utgår (valfritt) <input type="date" name="expires" min="' . e((new DateTimeImmutable('tomorrow', new DateTimeZone(FLOW_TZ)))->format('Y-m-d')) . '"></label> '
        . '<button class="btn btn-primary" type="submit">+ Skapa nyckel</button></form>';
    $keys = flow_api_key_list(flow_tenant_param(), $admin ? null : $userId);
    if ($keys === []) {
        $h .= '<p class="u-lead">Inga nycklar än.</p>';
    } else {
        $names = $admin ? flow_api_repo()->userNames(flow_tenant_param(), array_map(static fn (array $k): int => (int) $k['user_id'], $keys)) : [];
        $h .= '<div class="api-keys-scroll"><table class="mall-list api-keys-table"><thead><tr>'
            . ($admin ? '<th>Användare</th>' : '')
            . '<th>Etikett</th><th>Prefix</th><th>Behörighet</th><th>Skapad</th><th>Senast använd</th><th>Status</th><th>Åtgärder</th></tr></thead><tbody>';
        foreach ($keys as $k) {
            $active = $k['status'] === 'aktiv';
            $h .= '<tr>' . ($admin ? '<td class="api-keys-user">' . e($names[(int) $k['user_id']] ?? ('#' . (int) $k['user_id'])) . '</td>' : '')
                . '<td class="api-keys-label">' . e((string) $k['label']) . '</td>'
                . '<td class="api-keys-prefix"><code>' . e((string) $k['prefix']) . '…</code></td>'
                . '<td class="api-keys-scopes">' . e(implode(', ', (array) $k['scopes'])) . '</td>'
                . '<td class="api-keys-date">' . e((string) $k['created_at']) . '</td>'
                . '<td class="api-keys-date">' . e((string) ($k['last_used_at'] ?? '') !== '' ? (string) $k['last_used_at'] : 'aldrig') . '</td>'
                . '<td class="api-keys-status">' . e((string) $k['status']) . (!empty($k['expires_at']) && $active ? ' (utgår ' . e(substr((string) $k['expires_at'], 0, 10)) . ')' : '') . '</td>'
                . '<td class="api-keys-actions-cell"><div class="api-keys-actions">';
            if ($active) {
                $h .= '<form method="post" action="' . $action . '" onsubmit="return confirm(\'Återkalla nyckeln? Den slutar fungera direkt.\')">' . flow_csrf_field()
                    . '<input type="hidden" name="action" value="installningar.api_key_revoke"><input type="hidden" name="key_id" value="' . (int) $k['id'] . '">'
                    . '<button class="btn btn-danger-ghost" type="submit">Återkalla</button></form>';
            }
            $h .= '<form method="post" action="' . $action . '" onsubmit="return confirm(\'Ta bort nyckeln permanent ur listan? Det går inte att ångra.\')">' . flow_csrf_field()
                . '<input type="hidden" name="action" value="installningar.api_key_delete"><input type="hidden" name="key_id" value="' . (int) $k['id'] . '">'
                . '<button class="btn btn-danger-ghost api-key-delete-btn" type="submit">Ta bort</button></form>';
            $h .= '</div></td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    $h .= flow_api_keys_ai_modal_html(flow_api_keys_public_base());
    $h .= flow_api_keys_script_html();

    return $h . '</section>';
}
