<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/domain.php';

/**
 * Ärendenas POST-åtgärder (case.*). index.php har redan kört flow_require_csrf() och spärren för begränsad
 * roll före vi hamnar här. Tenant, författare och tid läses aldrig ur POST. Inget här skickar något utåt.
 */
function flow_cases_http_action(string $action): string
{
    if (!flow_cases_enabled()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $pdo = flow_case_pdo();
    if (!$pdo instanceof PDO) {
        throw new InvalidArgumentException('Ärenden kräver databasen.');
    }
    $id = (int) ($_POST['id'] ?? 0);
    $query = [];
    switch ($action) {
        case 'case.create':
            $id = flow_case_create($pdo, $_POST);
            $flash = 'Ärendet skapat.';
            break;
        case 'case.update':
            flow_case_update($pdo, $id, $_POST);
            $flash = 'Ärendet sparat.';
            break;
        case 'case.status':
            $flash = flow_case_set_status($pdo, $id, (string) ($_POST['to'] ?? ''));
            break;
        case 'case.take':
            $flash = flow_case_take($pdo, $id);
            break;
        case 'case.note':
            $isInternal = (string) ($_POST['is_internal'] ?? '1') !== '0';
            flow_case_add_note($pdo, $id, (string) ($_POST['body'] ?? ''), $isInternal);
            $flash = $isInternal ? 'Anteckningen sparad.' : 'Svaret sparat.';
            break;
        case 'case.priority':
            $to = (string) ($_POST['to'] ?? '');
            if (!isset(FLOW_CASE_PRIORITIES[$to])) {
                throw new InvalidArgumentException('Okänd prioritet.');
            }
            flow_case_load($pdo, $id);
            flow_case_repo($pdo)->setPriority($id, $to, flow_case_author(), flow_case_now());
            $flash = 'Prioritet ändrad.';
            break;
        case 'case.macro':
            $macroId = is_string($_POST['macro_id'] ?? null) ? $_POST['macro_id'] : '';
            flow_case_macro_apply($pdo, $id, $macroId);
            $query = ['makro' => $macroId];
            $flash = 'Makrot är kört. Inget svar har skickats.';
            break;
        case 'case.macro_save':
            flow_case_macro_save($pdo, $_POST);
            [$id, $query, $flash] = [0, ['vy' => 'makron'], 'Makrot sparat.'];
            break;
        case 'case.macro_delete':
            flow_case_macro_delete($pdo, is_string($_POST['macro_id'] ?? null) ? $_POST['macro_id'] : '');
            [$id, $query, $flash] = [0, ['vy' => 'makron'], 'Makrot borttaget.'];
            break;
        case 'case.delete':
            flow_case_delete($pdo, $id);
            $flash = 'Ärendet borttaget.';
            $id = 0;
            break;
        case 'case.create_from_inbox':
            $id = flow_case_create_from_inbox(
                $pdo,
                (string) ($_POST['thread_id'] ?? ''),
                (string) ($_POST['subject'] ?? ''),
                (string) ($_POST['contact_id'] ?? ''),
                (string) ($_POST['first_message'] ?? '') ?: null
            );
            $flash = 'Driftärende skapat.';
            break;
        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
    $GLOBALS['_FLOW_LAST_CASE_ID'] = $id;
    $GLOBALS['_FLOW_LAST_CASE_QUERY'] = $query; // makro=<id> fyller i svarsrutan, vy=makron är makrolistan

    return $flash;
}

function flow_cases_filter(?string $raw): string
{
    $raw = strtolower(trim((string) $raw));

    return in_array($raw, ['my_open', 'unassigned', 'waiting', 'resolved', 'all'], true) ? $raw : 'my_open';
}

function flow_cases_after_url(string $flash): string
{
    $id = (int) ($GLOBALS['_FLOW_LAST_CASE_ID'] ?? 0);
    $q = ['p' => 'arenden', 'f' => flow_cases_filter($_POST['f'] ?? null)];
    if ($id > 0) {
        $q['open'] = $id;
    }
    $q += (array) ($GLOBALS['_FLOW_LAST_CASE_QUERY'] ?? []);
    if ($flash !== '') {
        $q['flash'] = $flash;
    }

    return flow_url('index.php?' . http_build_query($q));
}
