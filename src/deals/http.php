<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/domain.php';

/**
 * Affärernas POST-åtgärder (deal.*). index.php har redan kört flow_require_csrf() och spärren för begränsad roll
 * (flow_handle_action) innan vi hamnar här; inget eget behövs. Tenant, författare och tid läses aldrig ur POST.
 * Inget i åtgärderna skickar något utåt.
 */
function flow_deals_http_action(string $action): string
{
    if (!flow_deals_enabled()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $pdo = flow_deal_pdo();
    if (!$pdo instanceof PDO) {
        throw new InvalidArgumentException('Affärer kräver databasen.');
    }
    $id = (int) ($_POST['id'] ?? 0);
    switch ($action) {
        case 'deal.create':
            $id = flow_deal_create($pdo, $_POST);
            $flash = 'Affären sparad.';
            break;
        case 'deal.update':
            flow_deal_update($pdo, $id, $_POST);
            $flash = 'Affären sparad.';
            break;
        case 'deal.step':
            $flash = flow_deal_set_step($pdo, $id, (string) ($_POST['to'] ?? ''));
            break;
        case 'deal.note':
            flow_deal_note_add($pdo, $id, (string) ($_POST['body'] ?? ''));
            $flash = 'Anteckningen sparad.';
            break;
        case 'deal.delete':
            flow_deal_delete($pdo, $id);
            $flash = 'Affären borttagen.';
            $id = 0;
            break;
        case 'deal.link':
            $kind = (string) ($_POST['kind'] ?? '');
            $ref = (string) ($_POST['ref_id'] ?? '');
            if ($kind === '' && is_string($_POST['link'] ?? null)) { // listan Koppla…: «slag|id». Servern kontrollerar om båda i flow_deal_link().
                [$kind, $ref] = array_pad(explode('|', (string) $_POST['link'], 2), 2, '');
            }
            flow_deal_link($pdo, $id, $kind, $ref);
            $flash = 'Kopplat.';
            break;
        case 'deal.unlink':
            flow_deal_unlink($pdo, $id, (int) ($_POST['link_id'] ?? 0));
            $flash = 'Kopplingen borttagen.';
            break;
        case 'deal.next_step':
            $flash = flow_deal_set_next_step($pdo, $id, $_POST);
            break;
        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
    $GLOBALS['_FLOW_LAST_DEAL_ID'] = $id;

    return $flash;
}

/** Filtret som sidan visar: open | won | lost | all. */
function flow_deals_filter(?string $raw): string
{
    $raw = strtolower(trim((string) $raw));

    return in_array($raw, ['open', 'won', 'lost', 'all'], true) ? $raw : 'open';
}

/** Adress tillbaka till sidan efter en åtgärd (PRG). Filtret kommer från formuläret och valideras; id från åtgärden. */
function flow_deals_after_url(string $flash): string
{
    $id = (int) ($GLOBALS['_FLOW_LAST_DEAL_ID'] ?? 0);
    $q = ['p' => 'affarer', 'f' => flow_deals_filter($_POST['f'] ?? null)];
    if (($_POST['vy'] ?? null) === 'tavla') {
        $q['vy'] = 'tavla';
    }
    if ($id > 0) {
        $q['open'] = $id;
    }
    if ($flash !== '') {
        $q['flash'] = $flash;
    }

    return flow_url('index.php?' . http_build_query($q));
}

/**
 * Blank länk till Sälj & drift (bara p och co) öppnar fliken Affärer först, men bara för kund med Sälj & drift.
 * Alla andra länkar till p=reminders (v, open, q, intent, who, tag, ny ...) och Flow (tenant 1) går som förut. Null = ingen omdirigering.
 *
 * @param array<string,mixed> $get
 */
function flow_deals_landing_redirect(array $get): ?string
{
    if (array_diff(array_keys($get), ['p', 'co']) !== [] || !flow_deals_enabled()) {
        return null;
    }
    $co = isset($get['co']) && is_string($get['co']) && $get['co'] !== '' ? ['co' => $get['co']] : [];

    return flow_url('index.php?' . http_build_query(['p' => 'arenden'] + $co));
}
