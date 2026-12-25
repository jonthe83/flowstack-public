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
 * Inställningar → Anslutna AI-klienter (OAuth 2.1 mot /api/mcp). Inloggad användare ser sina egna aktiva kopplingar
 * (en per familj: klient, behörighet, skapad, senast använd) och återkallar dem med ett klick. Admin ser alla aktiva
 * kopplingar i den egna kunden (aldrig en annan kunds), med användarens namn och e-post, och kan återkalla dem.
 * CSRF och inloggning som övriga inställningar. Fristående fil så att SettingsApiKeys.php inte rörs.
 */

require_once dirname(__DIR__) . '/api/oauth_service.php';
require_once __DIR__ . '/SettingsApiKeys.php';

/**
 * Återkallar en koppling. Returnerar kvittotexten.
 *
 * @param array<string, mixed> $post
 */
function flow_settings_oauth_action(array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    $userId = flow_api_keys_current_user_id();
    if ($userId === null) {
        return 'Anslutna AI-klienter kräver ett inloggat konto med e-post och lösenord.';
    }
    if ((string) ($post['action'] ?? '') !== 'installningar.oauth_revoke') {
        return 'Okänd åtgärd.';
    }
    try {
        // Admin: valfri koppling i den egna kunden. Annars bara den egna. Kunden filtreras alltid i repositoryt.
        $ok = flow_oauth_connection_revoke(flow_tenant_param(), (string) ($post['family_id'] ?? ''), $admin ? null : $userId);
    } catch (Throwable $e) {
        error_log('settings: oauth-kopplingar: ' . get_class($e));

        return 'Kunde inte spara. Försök igen om en stund.';
    }

    return $ok ? 'Kopplingen är återkallad.' : 'Kopplingen hittades inte.';
}

/** Kortet «Anslutna AI-klienter». $admin ser hela kundens kopplingar, annars bara de egna. */
function flow_oauth_clients_card_html(bool $admin): string
{
    $h = '<section class="u-card" id="anslutna-ai-klienter"><h2>Anslutna AI-klienter</h2>'
        . '<p class="u-lead">AI-klienter (till exempel Claude eller ChatGPT) som du har godkänt via inloggning med Flowstack (<code>/api/mcp</code>). '
        . 'De arbetar som du och kan aldrig skicka kundmejl eller SMS, ändra bokföring eller se Swish. Återkalla en koppling så slutar den fungera direkt.</p>';
    $userId = flow_api_keys_current_user_id();
    if ($userId === null) {
        return $h . '<p class="u-lead">Anslutna AI-klienter kräver ett inloggat konto med e-post och lösenord.</p></section>';
    }
    $tenant = flow_tenant_param();
    try {
        $rows = flow_oauth_connections($tenant, $admin ? null : $userId);
        $names = $admin ? flow_oauth_repo()->userDisplay($tenant, array_map(static fn (array $r): int => (int) $r['user_id'], $rows)) : [];
    } catch (Throwable $e) {
        error_log('settings: oauth-kopplingar: ' . get_class($e));

        return $h . '<p class="u-lead">Kopplingarna kunde inte läsas just nu.</p></section>';
    }
    if ($rows === []) {
        return $h . '<p class="u-lead">Inga anslutna AI-klienter.</p></section>';
    }
    $action = e(flow_url('index.php?p=installningar')) . '#anslutna-ai-klienter';
    $h .= '<table class="mall-list"><thead><tr>' . ($admin ? '<th>Användare</th>' : '') . '<th>Klient</th><th>Behörighet</th><th>Skapad</th><th>Senast använd</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>' . ($admin ? '<td>' . e($names[(int) $r['user_id']] ?? ('#' . (int) $r['user_id'])) . '</td>' : '')
            . '<td>' . e((string) $r['client_name']) . '</td>'
            . '<td>' . e(implode(', ', $r['scopes'])) . '</td>'
            . '<td>' . e((string) $r['created_at']) . '</td>'
            . '<td>' . e($r['last_used_at'] !== null && $r['last_used_at'] !== '' ? (string) $r['last_used_at'] : 'aldrig') . '</td>'
            . '<td><form method="post" action="' . $action . '" onsubmit="return confirm(\'Återkalla kopplingen? Klienten måste godkännas på nytt.\')">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="installningar.oauth_revoke"><input type="hidden" name="family_id" value="' . e((string) $r['family_id']) . '">'
            . '<button class="btn" type="submit">Återkalla</button></form></td></tr>';
    }

    return $h . '</tbody></table></section>';
}
