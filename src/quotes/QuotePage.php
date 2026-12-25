<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sidhjälpare för offertutskick. Ingen HTML och ingen SQL.
 */

/** Enda testmottagaren. Samma adress som inbox.quote_test. */
function flow_offert_utskick_test_to(): string
{
    return flow_test_recipient(null);
}

function flow_offert_utskick_allowed(): bool
{
    // Offerter-fliken postar offert.*, som bara Flow (tenant 1) når: andra tenanter ser ingen flik med döda knappar.
    return function_exists('flow_flow_only_allowed') && flow_flow_only_allowed()
        && function_exists('flow_is_admin') && flow_is_admin();
}

function flow_offert_utskick_days(array $in): int
{
    $days = (int) ($in['days'] ?? 30);
    if ($days < 1) {
        $days = 30;
    }
    if ($days > 365) {
        $days = 365;
    }

    return $days;
}

/**
 * Samma funktioner som hookarna. Mottagare, dry och limit kommer inte från formuläret.
 *
 * @param array<string, mixed> $post
 * @return array<string, mixed>
 */
function flow_offert_utskick_act(array $post): array
{
    $action = (string) ($post['action'] ?? '');
    if (function_exists('flow_offert_utskick_mall_actions') && in_array($action, flow_offert_utskick_mall_actions(), true)) {
        return flow_offert_utskick_mall_act($post);
    }
    $days = flow_offert_utskick_days($post);
    if ($action === 'offert.enable') {
        $res = flow_inkorg_enable_auto_quote(['dry' => 0]);
        $res['kind'] = 'enable';

        return $res;
    }
    if ($action === 'offert.test_preview') {
        $res = flow_inkorg_quote_test(['dry' => 1]);
        $res['kind'] = 'test';

        return $res;
    }
    if ($action === 'offert.test_send') {
        $res = flow_inkorg_quote_test(['dry' => 0, 'to' => flow_offert_utskick_test_to()]);
        $res['kind'] = 'test';

        return $res;
    }
    if ($action === 'offert.test_send_one') {
        // Bara en mall, bara till testmottagaren. Okänt mall-id ger fel och inget skickas.
        $mall = trim((string) ($post['mall'] ?? ''));
        $res = flow_inkorg_quote_test(['dry' => 0, 'to' => flow_offert_utskick_test_to(), 'mall' => $mall !== '' ? $mall : '-']);
        $res['kind'] = 'test';
        $res['mall'] = $mall;
        $res['one'] = true;

        return $res;
    }
    if ($action === 'offert.backfill_preview') {
        $res = flow_inkorg_quote_backfill(['dry' => 1, 'days' => $days, 'limit' => 25]);
        $res['kind'] = 'backfill';
        if (!empty($res['ok'])) {
            // Servern minns förhandsgranskningen, så att utskicket kräver den.
            $_SESSION['flow_offert_bakat_preview'] = ['days' => $days, 'at' => time()];
        }

        return $res;
    }
    if ($action === 'offert.backfill_send') {
        $seen = $_SESSION['flow_offert_bakat_preview'] ?? null;
        $okPreview = is_array($seen)
            && (int) ($seen['days'] ?? -1) === $days
            && (int) ($seen['at'] ?? 0) >= time() - 1800;
        if (!$okPreview) {
            return ['ok' => false, 'error' => 'Förhandsgranska utskicket först.', 'sent' => 0, 'would_send' => false, 'kind' => 'backfill', 'rows' => []];
        }
        // Ett utskick per förhandsgranskning.
        unset($_SESSION['flow_offert_bakat_preview']);
        $res = flow_inkorg_quote_backfill(['dry' => 0, 'days' => $days, 'limit' => 25]);
        $res['kind'] = 'backfill';

        return $res;
    }

    return ['ok' => false, 'error' => 'okänd åtgärd', 'sent' => 0, 'would_send' => false, 'kind' => '', 'rows' => []];
}

function flow_offert_utskick_mall_label(array $row): string
{
    $product = (string) ($row['product'] ?? '');
    $mall = (string) ($row['mall'] ?? '');
    if ($product === 'Sol' || $product === 'Sol+batteri') {
        if ($mall === 'A') {
            return 'Sol köpt';
        }
        if ($mall === 'B') {
            return 'Sol eget';
        }

        return '';
    }

    return $mall === 'A' ? 'Sol köpt' : ($mall === 'B' ? 'Sol eget' : '');
}

function flow_offert_utskick_outcome(array $row): string
{
    $action = (string) ($row['action'] ?? '');
    $why = trim((string) ($row['why'] ?? ''));
    $missing = trim((string) ($row['missing'] ?? ''));
    $at = trim((string) ($row['mailed_at'] ?? ''));
    if ($action === 'redan_mailad') {
        return 'redan mailad' . ($at !== '' ? ' ' . $at : '');
    }
    if ($action === 'would_send') {
        return 'skulle skickas';
    }
    if ($action === 'sent') {
        return 'skickad';
    }
    if ($action === 'would_hold' || $action === 'hold' || $action === 'skip' || $action === 'redan_offert' || $action === 'history_unread' || $action === 'tak') {
        return $why !== '' ? $why : $action;
    }
    if ($action === 'missing' || $action === 'refused') {
        return $missing !== '' ? $missing : $action;
    }

    return $why !== '' ? $why : $action;
}

function flow_offert_utskick_safe(string $text): string
{
    $text = function_exists('flow_auto_mask_text') ? flow_auto_mask_text($text) : $text;

    return e($text);
}

function flow_utskick_normalize_flik(string $flik): string
{
    $flik = strtolower(trim($flik));

    return in_array($flik, ['alla', 'notiser', 'offerter', 'bakat', 'nyhetsbrev'], true) ? $flik : 'alla';
}

/** Gamla GET p=notiser och p=offertutskick. Filhämtning och skalets partial för notiser stannar. */
function flow_utskick_should_redirect(string $page): bool
{
    if ($page !== 'notiser' && $page !== 'offertutskick') {
        return false;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return false;
    }
    if ($page === 'notiser' && trim((string) ($_GET['fil'] ?? '')) !== '') {
        return false;
    }
    if ($page === 'notiser' && function_exists('flow_shell_wants_partial') && flow_shell_wants_partial()) {
        return false;
    }

    return true;
}

function flow_utskick_legacy_target(string $page): string
{
    $flik = $page === 'offertutskick' ? 'offerter' : 'notiser';
    $q = ['p' => 'utskick', 'flik' => $flik];
    foreach (['co', 'ch', 'st', 'q', 'flash'] as $key) {
        $value = trim((string) ($_GET[$key] ?? ''));
        if ($value !== '') {
            $q[$key] = $value;
        }
    }

    return flow_url('index.php?' . http_build_query($q));
}
