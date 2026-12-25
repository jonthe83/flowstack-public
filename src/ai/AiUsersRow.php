<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiGateway.php';

/**
 * Raden för AI-kontot i tabellen Personer (Användare, p=inloggdiag). Ett eget konto som inte kan logga in: ingen
 * auth-rad, inget lösenord, inga formulär och inget name-attribut för roll. Rättigheterna ändras bara på AI-sidan
 * (länken). Tom sträng när flaggan är av, så att Användare-sidan ser exakt likadan ut som före steg 1.
 */
function flow_ai_users_row_html(int $tenant): string
{
    if (!flow_ai_tenant_ok($tenant)) { // samma spärr som gatewayen: flagga på och rätt tenant
        return '';
    }
    $on = (bool) flow_ai_repo()->settings()['account_active'];
    $badge = $on ? '<span class="login-badge is-ok">Aktiv</span>' : '<span class="login-badge">Av</span>';
    $dash = '<span class="login-miss">—</span>';

    return '<tr class="ai-user-row"><td><strong>AI-medarbetare</strong><span class="ai-user-sub">Eget konto · kan inte logga in själv</span></td>'
        . '<td>AI-konto</td><td>' . $dash . '</td><td>' . $dash . '</td><td>' . $badge . '</td>'
        . '<td><a class="btn-link" href="' . e(flow_url('index.php?p=ai-medarbetare&t=konto')) . '">Rättigheter</a></td></tr>';
}
