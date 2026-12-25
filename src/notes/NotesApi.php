<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/NotesDomain.php';

/**
 * Sidans åtgärder för anteckningar. Behörigheten sitter kvar i index.php.
 * Reglerna anropas. Repositoryt anropas inte härifrån.
 * Importen skriver inte notes.json och skickar inget.
 */

function flow_notes_http_action(string $action): string
{
    switch ($action) {
        case 'notes.create':
            $row = flow_notes_create($_POST);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;

            return 'Anteckning skapad.';

        case 'notes.update':
            try {
                $row = flow_notes_update((int) ($_POST['id'] ?? 0), $_POST);
            } catch (FlowNotesConflictException $e) {
                if (!flow_wants_json()) {
                    throw $e;
                }
                flow_json(['ok' => false, 'conflict' => true, 'error' => $e->getMessage(), 'row' => $e->row], 409);
            }
            $GLOBALS['_FLOW_LAST_ROW'] = $row;

            return 'Sparad.';

        case 'notes.delete':
            flow_notes_delete((int) ($_POST['id'] ?? 0));
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => 0];

            return 'Borttagen.';

        case 'notes.photo':
            $file = is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : [];
            $row = flow_notes_add_photo((int) ($_POST['id'] ?? 0), $file);
            $GLOBALS['_FLOW_LAST_ROW'] = $row;

            return 'Bild tillagd.';

        case 'notes.photo_delete':
            $row = flow_notes_delete_photo((int) ($_POST['id'] ?? 0), (string) ($_POST['photo'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = $row;

            return 'Bild borttagen.';

        case 'notes.restore':
        case 'notes.meta':
        case 'notes.version_restore':
        case 'notes.section_save':
        case 'notes.section_archive':
        case 'notes.link':
        case 'notes.mention':
        case 'notes.task':
            if (!flow_copy_core()) {
                throw new InvalidArgumentException('Okänd åtgärd.');
            }
            $id = (int) ($_POST['id'] ?? 0);
            $section = trim((string) ($_POST['section'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = match ($action) {
                'notes.restore' => flow_notes_team_trash($id, false),
                'notes.meta' => flow_notes_team_meta($id, $_POST),
                'notes.version_restore' => flow_notes_team_version_restore($id, (int) ($_POST['version'] ?? -1)),
                'notes.section_save' => flow_notes_team_section_save($section, (string) ($_POST['name'] ?? '')),
                'notes.section_archive' => flow_notes_team_section_archive($section, (string) ($_POST['archive'] ?? '1') === '1'),
                'notes.link' => flow_notes_link($id, (string) ($_POST['kind'] ?? ''), trim((string) ($_POST['target'] ?? ''))),
                'notes.mention' => flow_notes_mention($id, trim((string) ($_POST['person'] ?? ''))),
                'notes.task' => flow_notes_task($id, (string) ($_POST['text'] ?? '')),
            };

            return 'Sparad.';

        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
}

function flow_notes_http_page(?string $error = null): void
{
    $photo = trim((string) ($_GET['photo'] ?? ''));
    if ($photo !== '') {
        flow_notes_send_photo((int) ($_GET['id'] ?? 0), $photo);
    }
    $intent = (string) ($_GET['intent'] ?? '');
    if (flow_copy_core()) {
        flow_notes_http_team_page($intent, $error);

        return;
    }
    if ($intent === 'list') {
        flow_json([
            'ok' => true,
            'notes' => flow_notes_list((string) ($_GET['q'] ?? ''), (string) ($_GET['section'] ?? '')),
        ]);
    }
    if ($intent === 'get') {
        $row = flow_notes_get((int) ($_GET['id'] ?? 0));
        flow_json(['ok' => $row !== null, 'row' => $row]);
    }
    $notes = flow_notes_list();
    $openId = (int) ($_GET['id'] ?? 0);
    // Listan ovan är hela dokumentet utan filter, så den öppna raden finns där. Ingen ny läsning.
    $open = $notes[0] ?? null;
    if ($openId > 0) {
        $open = null;
        foreach ($notes as $note) {
            if ((int) $note['id'] === $openId) {
                $open = $note;
                break;
            }
        }
    }
    $sections = flow_notes_sections();
    $body = require dirname(__DIR__) . '/pages/notes.php';
    flow_layout('Anteckningar · FLOW', 'notes', $body);
}

/** Kundernas sida (tenant ≥ 2). Hela listan följer med, även papperskorgen: sidan filtrerar själv. */
function flow_notes_http_team_page(string $intent, ?string $error): void
{
    if ($intent === 'history') {
        flow_json(['ok' => true, 'versions' => flow_notes_team_history((int) ($_GET['id'] ?? 0))]);
    }
    if ($intent === 'targets') {
        flow_json(['ok' => true, 'hits' => flow_notes_link_search((string) ($_GET['kind'] ?? ''), (string) ($_GET['q'] ?? ''))]);
    }
    $seed = ['notes' => flow_notes_list('', '', true), 'sections' => flow_notes_team_sections()];
    if ($intent === 'list') {
        flow_json(['ok' => true] + $seed);
    }
    $seed += ['openId' => (int) ($_GET['id'] ?? 0), 'me' => flow_notes_team_me()['name'], 'people' => flow_notes_colleagues(), 'kinds' => flow_notes_link_kinds()];
    $body = require dirname(__DIR__) . '/pages/notes_team.php';
    flow_layout('Anteckningar · FLOW', 'notes', $body);
}

function flow_notes_send_photo(int $id, string $photoId): void
{
    $row = flow_notes_get($id);
    if ($row === null || !preg_match('/^[a-f0-9]{16}$/', $photoId)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Hittades inte.';
        exit;
    }
    $found = null;
    foreach ($row['photos'] as $photo) {
        if (($photo['id'] ?? '') === $photoId) {
            $found = $photo;
            break;
        }
    }
    if ($found === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Hittades inte.';
        exit;
    }
    $path = null;
    $bases = [flow_notes_photos_dir(), flow_public_data_dir() . '/notes-photos'];
    foreach ($bases as $base) {
        foreach (['png', 'jpg', 'webp'] as $ext) {
            $try = $base . '/' . $id . '/' . $photoId . '.' . $ext;
            if (is_file($try)) {
                $path = $try;
                break 2;
            }
        }
    }
    $s3 = $path === null ? flow_notes_s3_read($id, $photoId) : null;
    if ($s3 !== null && $s3['state'] !== 'ok') {
        http_response_code($s3['state'] === 'down' ? 502 : 404);
        header('Content-Type: text/plain; charset=utf-8');
        echo $s3['state'] === 'down' ? 'Bilden kunde inte hämtas.' : 'Hittades inte.';
        exit;
    }
    header('Content-Type: ' . ($s3['mime'] ?? (string) ($found['mime'] ?? 'image/jpeg')));
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) ($s3 !== null ? strlen($s3['bytes']) : filesize($path)));
    header('Content-Disposition: inline; filename="' . basename((string) $found['name']) . '"');
    header('Cache-Control: private, no-store');
    if ($s3 !== null) {
        echo $s3['bytes'];
    } else {
        readfile($path);
    }
    exit;
}

/** @param array<string, mixed> $input
 *  @return array<string, mixed>
 */
function flow_notes_import_dispatch(array $input): array
{
    $dry = flow_notes_import_is_dry($input);
    $pdo = flow_notes_store_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas.', 'dry' => $dry ? 1 : 0, 'status' => 400];
    }
    flow_notes_store_ensure($pdo);
    $json = flow_notes_json_read() ?? flow_notes_store_empty();
    if (flow_notes_store_is_imported($pdo)) {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'inserted' => 0,
            'skipped' => count($json['notes']),
            'json_rows' => count($json['notes']),
        ];
    }
    if ($dry) {
        $have = flow_notes_store_id_set($pdo);
        $inserted = 0;
        $skipped = 0;
        foreach ($json['notes'] as $row) {
            if (!is_array($row)) {
                $skipped++;
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($have[$id])) {
                $skipped++;
                continue;
            }
            $inserted++;
        }
        return [
            'ok' => true,
            'dry' => 1,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'json_rows' => count($json['notes']),
        ];
    }
    try {
        $copied = flow_pdo_transaction($pdo, static function (PDO $pdo): array {
            $copied = flow_notes_store_copy_json($pdo);
            flow_notes_store_put_state($pdo, $copied['next_id'], 1);

            return $copied;
        });
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Importen stoppades.', 'dry' => 0, 'status' => 400];
    }
    return [
        'ok' => true,
        'dry' => 0,
        'inserted' => $copied['inserted'],
        'skipped' => $copied['skipped'],
        'json_rows' => $copied['json_rows'],
    ];
}
