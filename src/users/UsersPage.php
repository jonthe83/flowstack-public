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
 * Sidan Användare och åtgärden user.responsibility.
 * Samma HTML och samma svarskoder som tidigare. Ingen SQL.
 */

function flow_login_city_label(string $city): string
{
    return match ($city) {
        'hq' => 'Huvudkontor',
        'branch' => 'Filial',
        default => $city,
    };
}

function flow_login_diag_allowed(): bool
{
    return function_exists('flow_is_admin') && flow_is_admin();
}

/** POST p=inloggdiag. GET ritas av index.php inuti Övrigt. Ingen DDL här. */
function flow_login_diag_page(): void
{
    if (strtolower((string) ($_GET['p'] ?? '')) !== 'inloggdiag') {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (!flow_login_diag_allowed()) {
        http_response_code(403);
        echo 'Bara admin.';
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'account.invite' || $action === 'account.invite_resend') {
        // Kunden från inloggningen, aldrig ur formuläret. Svaret ritas direkt så att en länk (vid mejlfel) visas en gång.
        require_once dirname(__DIR__) . '/account_invite_add.php';
        $GLOBALS['_FLOW_ACCOUNT_INVITE_RESULT'] = flow_account_invite_handle_post($_POST, function_exists('flow_csrf_ok') && flow_csrf_ok(), true, flow_auth_tenant_id());
        if (!function_exists('flow_layout')) {
            require_once dirname(__DIR__) . '/layout.php';
        }
        flow_layout('Användare · FLOW', 'links', require dirname(__DIR__) . '/pages/inloggningar.php');
        exit;
    }
    if ($action === 'user.delete') {
        // Kunden från inloggningen, aldrig ur formuläret. Steg 1 visar bekräftelse, steg 2 (confirm=1) raderar.
        require_once dirname(__DIR__) . '/account_delete.php';
        $res = flow_account_delete_handle_post($_POST, function_exists('flow_csrf_ok') && flow_csrf_ok(), true, flow_auth_tenant_id());
        if ($res['status'] === 200 && is_array($res['confirm'])) {
            if (!function_exists('flow_layout')) {
                require_once dirname(__DIR__) . '/layout.php';
            }
            $url = flow_url('index.php?p=inloggdiag');
            flow_layout('Ta bort konto · FLOW', 'links', flow_account_delete_confirm_html($res['confirm'], $url));
            exit;
        }
        if ($res['status'] !== 303) {
            http_response_code($res['status']);
            echo e($res['message']);
            exit;
        }
        header('Location: ' . flow_url('index.php?p=inloggdiag') . '#roller', true, 303);
        exit;
    }
    if ($action === 'tenant.mfa_policy' || $action === 'user.role') {
        // Kunden från inloggningen, aldrig ur formuläret.
        require_once dirname(__DIR__) . '/login_settings.php';
        $res = flow_login_settings_post($_POST, function_exists('flow_csrf_ok') && flow_csrf_ok(), true, flow_auth_tenant_id());
        if ($res['status'] === 200 && isset($res['confirm'])) {
            if (!function_exists('flow_layout')) {
                require_once dirname(__DIR__) . '/layout.php';
            }
            flow_layout('MFA-nivå · FLOW', 'links', flow_mfa_policy_confirm_html($res['confirm'], flow_url('index.php?p=inloggdiag')));
            exit;
        }
        if ($res['status'] !== 303) {
            http_response_code($res['status']);
            echo e($res['message']) . (isset($res['link']) ? ' <a href="' . e($res['link']) . '">Gå till uppsättningen</a>' : '');
            exit;
        }
        header('Location: ' . flow_url('index.php?p=inloggdiag') . '#roller', true, 303);
        exit;
    }
    if ($action === 'user.responsibility') {
        if (!function_exists('flow_csrf_ok') || !flow_csrf_ok()) {
            http_response_code(419);
            echo 'Ogiltig session. Ladda om sidan.';
            exit;
        }
        $pid = trim((string) ($_POST['person'] ?? ''));
        $known = false;
        foreach (flow_people() as $p) {
            if (is_array($p) && (string) ($p['id'] ?? '') === $pid) {
                $known = true;
                break;
            }
        }
        if (!$known || !function_exists('flow_user_responsibility_save')) {
            http_response_code(400);
            echo 'Okänd person.';
            exit;
        }
        $me = function_exists('flow_personal_login_person') ? flow_personal_login_person() : null;
        // Utan produktmatris finns inga resp-rutor i formuläret: då behålls personens regler i stället för att nollas.
        $rules = flow_users_resp_ext('grid') !== null
            ? flow_user_responsibility_rules_from_post(is_array($_POST['resp'] ?? null) ? $_POST['resp'] : [])
            : (flow_user_responsibility_get($pid)['rules'] ?? []);
        if (!flow_user_responsibility_save($pid, (string) ($_POST['note'] ?? ''), $rules, is_array($me) ? (string) ($me['id'] ?? '') : 'admin')) {
            http_response_code(503);
            echo 'Kunde inte spara (ingen databas).';
            exit;
        }
        $back = flow_url('index.php?p=inloggdiag') . '#u-' . rawurlencode($pid);
        header('Location: ' . $back, true, 303);
        exit;
    }
    $cell = $action === 'user.responsibility.cell' ? flow_users_resp_ext('cell') : null;
    if ($cell !== null) {
        $cell();
        exit;
    }
    http_response_code(400);
    echo 'Okänd åtgärd.';
    exit;
}

/** GET p=whodiag (bara inloggad): kodlista + senaste diagnosraderna. */
function flow_who_diag_page(): void
{
    if (strtolower((string) ($_GET['p'] ?? '')) !== 'whodiag' || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $rows = [];
    $sqlRows = function_exists('flow_log_who_diag_tail') ? flow_log_who_diag_tail(300) : null;
    if (is_array($sqlRows)) {
        $rows = $sqlRows;
    }
    $path = flow_who_diag_path();
    if ($rows === [] && !is_array($sqlRows) && is_file($path)) {
        foreach (array_slice((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -300) as $line) {
            $r = json_decode((string) $line, true);
            if (is_array($r)) {
                $rows[] = $r;
            }
        }
    }
    $rows = array_reverse($rows);
    echo '<!doctype html><meta charset="utf-8"><title>whodiag</title><style>body{font:12px system-ui;margin:12px}td,th{border:1px solid #ccc;padding:2px 4px;text-align:left}</style>';
    $mine = flow_who_cookie_info();
    echo '<p>Din kaka: ver=' . e($mine['ver']) . ' fp=' . e((string) $mine['fp']) . ' me=' . e((string) (flow_who_me_person()['id'] ?? '')) . ' (' . e(flow_who_me_source()) . ')</p>';
    echo '<h2>Senaste sidladdningar</h2><table id="diag"><tr>';
    $cols = ['at', 'page', 'm', 'intent', 'co', 'ver', 'fp', 'key', 'email', 'me', 'me_src', 'who', 'who_src', 'q_who', 'picker', 'ws', 'migrated', 'ua'];
    foreach ($cols as $c) {
        echo '<th>' . e($c) . '</th>';
    }
    echo '</tr>';
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($cols as $c) {
            $v = $r[$c] ?? '';
            echo '<td>' . e(is_bool($v) ? ($v ? '1' : '') : (string) $v) . '</td>';
        }
        echo '</tr>';
    }
    echo '</table>';
    exit;
}

function flow_resp_avatar(string $name, string $personId): string
{
    $letter = mb_strtoupper(mb_substr(trim($name) !== '' ? $name : $personId, 0, 1, 'UTF-8'), 'UTF-8');

    return '<span class="resp-av" aria-hidden="true">' . e($letter !== '' ? $letter : '?') . '</span>';
}

/**
 * Flows produktansvarsrutnät (kunder/flow/personer_ansvar.php, krok users_responsibility). Kunder utan kroken får ingen
 * matris, ingen ingress och inga cellrutor. Kärnan vet inte vad rutnätet innehåller.
 */
function flow_users_resp_ext(string $part): ?callable
{
    if (!function_exists('flow_ext')) {
        return null;
    }
    $hooks = flow_ext('users_responsibility');
    $hook = is_array($hooks) ? ($hooks[$part] ?? null) : null;

    return is_callable($hook) ? $hook : null;
}

/** Ingressen på Användare. Bara kunder med produktansvarsrutnätet har den. */
function flow_users_responsibility_intro_html(): string
{
    $intro = flow_users_resp_ext('intro');

    return $intro !== null ? (string) $intro() : '';
}

/** Översiktsrutnätet. Utan krok: inget (offertavsändaren sätts bara via rutnätet). */
function flow_users_responsibility_matrix_html(): string
{
    $matrix = flow_users_resp_ext('matrix');
    if ($matrix !== null) {
        return (string) $matrix();
    }

    return '';
}

/** Användare: översiktsmatris plus en rad per person (namnet en gång). */
function flow_users_responsibility_html(): string
{
    if (!function_exists('flow_user_responsibility_all')) {
        return '';
    }
    flow_user_responsibility_reset_cache();
    $all = flow_user_responsibility_all(true);
    $grid = flow_users_resp_ext('grid');
    $html = '<div class="resp-page" id="ansvar">' . flow_users_responsibility_matrix_html()
        . '<details class="users-list"><summary>Redigera per person</summary>';
    foreach (flow_people() as $person) {
        if (!is_array($person)) {
            continue;
        }
        $pid = (string) ($person['id'] ?? '');
        $name = (string) ($person['name'] ?? $pid);
        $cur = $all[$pid] ?? ['note' => '', 'rules' => []];
        $html .= '<section class="user-card" id="u-' . e($pid) . '"><h2>' . e($name) . '</h2>'
            . '<p class="muted">' . e(flow_login_city_label((string) ($person['company'] ?? ''))) . '</p>'
            . '<form method="post" action="' . e(flow_url('index.php?p=inloggdiag')) . '">'
            . (function_exists('flow_csrf_field') ? flow_csrf_field() : '')
            . '<input type="hidden" name="action" value="user.responsibility">'
            . '<input type="hidden" name="person" value="' . e($pid) . '">'
            . '<label>Ansvarsområde<br><textarea name="note" rows="2" cols="60">' . e($cur['note']) . '</textarea></label>';
        if ($grid !== null) {
            $html .= $grid($cur['rules']);
        }
        $html .= '<button type="submit">Spara</button></form></section>';
    }
    return $html . '</details></div>';
}
