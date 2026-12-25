<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Anteckningar. Regler, normalisering och bildfiler.
 * SQL mot notes och notes_state ligger i NotesRepository.
 * Inget utskick.
 */
const FLOW_NOTES_MAX_BYTES = 8 * 1024 * 1024;
const FLOW_NOTES_MAX_PHOTOS = 20;
const FLOW_NOTES_TYPES = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
];

function flow_notes_is_public_store(string $path): bool
{
    $norm = str_replace('\\', '/', $path);
    $public = rtrim(str_replace('\\', '/', flow_public_data_dir()), '/');
    $private = rtrim(str_replace('\\', '/', flow_data_dir()), '/');
    $inPublic = $norm === $public || str_starts_with($norm, $public . '/');
    $inPrivate = $norm === $private || str_starts_with($norm, $private . '/');
    return $inPublic && !$inPrivate;
}

function flow_notes_path(): string
{
    $private = flow_data_dir() . '/notes.json';
    $landed = flow_data_file('notes.json');
    if (flow_notes_is_public_store($landed)) {
        return $private;
    }
    return $landed;
}

function flow_notes_photos_dir(): string
{
    $private = flow_data_dir() . '/notes-photos';
    $legacy = flow_public_data_dir() . '/notes-photos';
    $legacyNorm = rtrim(str_replace('\\', '/', $legacy), '/');
    $privateNorm = rtrim(str_replace('\\', '/', $private), '/');
    if ($legacyNorm !== $privateNorm && is_dir($legacy)) {
        flow_adopt_private_tree($legacy, $private);
    }
    return $private;
}

function flow_notes_sections(): array
{
    return [
        'faltnoteringar' => 'Fältnoteringar',
    ];
}

function flow_notes_section_label(string $key): string
{
    return flow_notes_sections()[$key] ?? 'Fältnoteringar';
}

function flow_notes_ensure(): bool
{
    $photos = flow_notes_photos_dir();
    if (!is_dir($photos)) {
        @mkdir($photos, 0775, true);
    }
    if (flow_notes_store_ready()) {
        return true;
    }
    $path = flow_notes_path();
    if (is_readable($path)) {
        return true;
    }
    $legacy = flow_public_data_dir() . '/notes.json';
    return is_readable($legacy);
}

/**
 * @template T
 * @param callable(array{next_id:int,notes:list<array<string,mixed>>}):T $fn
 * @return T
 */
function flow_notes_mutate(callable $fn): mixed
{
    if (!flow_notes_ensure()) {
        throw new RuntimeException('Kunde inte spara anteckningen.');
    }
    return flow_notes_store_mutate($fn);
}

function flow_notes_load(): array
{
    flow_notes_ensure();
    return flow_notes_store_load();
}

function flow_notes_normalize_section(string $raw): string
{
    $raw = trim($raw);
    if (flow_copy_core()) { // teamets egna avsnitt; att det finns kontrolleras när anteckningen läggs dit
        return preg_match('/^[a-z0-9]{1,32}$/', $raw) === 1 ? $raw : 'faltnoteringar';
    }
    return array_key_exists($raw, flow_notes_sections()) ? $raw : 'faltnoteringar';
}

function flow_notes_parse_local(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $raw, $tz);
        if ($dt instanceof DateTimeImmutable) {
            if ($fmt === 'Y-m-d') {
                $dt = $dt->setTime((int) $dt->format('H'), (int) $dt->format('i'), 0);
            }
            return $dt->format('Y-m-d H:i:s');
        }
    }
    try {
        return (new DateTimeImmutable($raw, $tz))->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return null;
    }
}

function flow_notes_normalize(array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $photos = [];
    foreach (is_array($row['photos'] ?? null) ? $row['photos'] : [] as $photo) {
        if (!is_array($photo)) {
            continue;
        }
        $pid = trim((string) ($photo['id'] ?? ''));
        if ($pid === '' || !preg_match('/^[a-f0-9]{16}$/', $pid)) {
            continue;
        }
        $photos[] = [
            'id' => $pid,
            'name' => trim((string) ($photo['name'] ?? 'bild.jpg')),
            'mime' => trim((string) ($photo['mime'] ?? 'image/jpeg')),
            'size' => (int) ($photo['size'] ?? 0),
        ] + (is_array($photo['s3'] ?? null) ? ['s3' => $photo['s3']] : []); // aldrig ut till sidan, se flow_notes_public
    }
    $out = [
        'id' => $id,
        'title' => trim((string) ($row['title'] ?? '')),
        'body' => (string) ($row['body'] ?? ''),
        'section' => flow_notes_normalize_section((string) ($row['section'] ?? 'faltnoteringar')),
        'event_at' => flow_notes_parse_local($row['event_at'] ?? null) ?? flow_now(),
        'event_end' => flow_notes_parse_local($row['event_end'] ?? null),
        'created_at' => (string) ($row['created_at'] ?? flow_now()),
        'updated_at' => (string) ($row['updated_at'] ?? flow_now()),
        'photos' => $photos,
    ];
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    if ($contactId !== '') {
        $out['contact_id'] = $contactId;
    }
    foreach (FLOW_NOTES_TEAM_KEYS as $key) { // finns bara på kundernas anteckningar
        if (!empty($row[$key])) {
            $out[$key] = $row[$key];
        }
    }
    return $out;
}

function flow_notes_sv_date(string $local): string
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $local, $tz) ?: new DateTimeImmutable($local, $tz);
    $months = [1 => 'januari', 2 => 'februari', 3 => 'mars', 4 => 'april', 5 => 'maj', 6 => 'juni', 7 => 'juli', 8 => 'augusti', 9 => 'september', 10 => 'oktober', 11 => 'november', 12 => 'december'];
    return (int) $dt->format('j') . ' ' . $months[(int) $dt->format('n')] . ' ' . $dt->format('Y');
}

function flow_notes_sv_time(string $local): string
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $local, $tz) ?: new DateTimeImmutable($local, $tz);
    return $dt->format('H:i');
}

function flow_notes_event_label(array $row): string
{
    $start = (string) ($row['event_at'] ?? '');
    if ($start === '') {
        return '';
    }
    $label = flow_notes_sv_date($start);
    $from = flow_notes_sv_time($start);
    $end = trim((string) ($row['event_end'] ?? ''));
    if ($end !== '') {
        $label .= ' · ' . $from . '–' . flow_notes_sv_time($end);
    } elseif ($from !== '00:00') {
        $label .= ' · ' . $from;
    }
    return $label;
}

function flow_notes_public(array $row): array
{
    $norm = flow_notes_normalize($row);
    $photos = [];
    foreach ($norm['photos'] as $photo) {
        $photos[] = [
            'id' => $photo['id'],
            'name' => $photo['name'],
            'mime' => $photo['mime'],
            'size' => $photo['size'],
        ];
    }
    return (flow_copy_core() ? flow_notes_team_public($norm) : []) + [
        'id' => $norm['id'],
        'title' => $norm['title'],
        'body' => $norm['body'],
        'section' => $norm['section'],
        'section_label' => flow_notes_section_label($norm['section']),
        'event_at' => $norm['event_at'],
        'event_end' => $norm['event_end'],
        'event_date' => substr($norm['event_at'], 0, 10),
        'event_start' => substr($norm['event_at'], 11, 5),
        'event_end_time' => $norm['event_end'] !== null ? substr($norm['event_end'], 11, 5) : '',
        'event_label' => flow_notes_event_label($norm),
        'list_date' => flow_notes_sv_date($norm['event_at']),
        'created_at' => $norm['created_at'],
        'updated_at' => $norm['updated_at'],
        'updated_label' => 'Senast sparad: ' . flow_notes_sv_date($norm['updated_at']) . ', ' . flow_notes_sv_time($norm['updated_at']),
        'photos' => $photos,
    ];
}

/** $trash = true tar med anteckningarna i papperskorgen (bara kunder har en). */
function flow_notes_list(string $q = '', string $section = '', bool $trash = false): array
{
    $needle = function_exists('mb_strtolower') ? mb_strtolower(trim($q), 'UTF-8') : strtolower(trim($q));
    $section = trim($section);
    $out = [];
    foreach (flow_notes_load()['notes'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $norm = flow_notes_normalize($row);
        if ((!$trash && !empty($norm['deleted_at'])) || !flow_notes_team_visible($norm)) {
            continue;
        }
        if ($section !== '' && $section !== 'all' && $norm['section'] !== $section) {
            continue;
        }
        if ($needle !== '') {
            $hay = ($norm['title'] . ' ' . flow_notes_team_plain($norm['body']));
            $hay = function_exists('mb_strtolower') ? mb_strtolower($hay, 'UTF-8') : strtolower($hay);
            if (!str_contains($hay, $needle)) {
                continue;
            }
        }
        $out[] = flow_notes_public($norm);
    }
    usort($out, static function (array $a, array $b): int {
        $cmp = strcmp((string) $b['event_at'], (string) $a['event_at']);
        return $cmp !== 0 ? $cmp : ((int) $b['id'] <=> (int) $a['id']);
    });
    return $out;
}

function flow_notes_get(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    foreach (flow_notes_load()['notes'] as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $id) {
            return flow_notes_team_visible($row) ? flow_notes_public($row) : null;
        }
    }
    return null;
}

function flow_notes_create(array $input = []): array
{
    $now = flow_now();
    $team = flow_copy_core() ? flow_notes_team_new($input) : [];
    return flow_notes_mutate(static function (array &$data) use ($input, $now, $team): array {
        $have = isset($team['booking']) ? flow_notes_team_for_booking($data['notes'], $team['booking']) : null;
        if ($have !== null) {
            return flow_notes_public($have);
        }
        $id = (int) ($data['next_id'] ?? 1);
        $data['next_id'] = $id + 1;
        $event = flow_notes_parse_local($input['event_at'] ?? null) ?? $now;
        $row = flow_notes_normalize($team + [
            'id' => $id,
            'title' => trim((string) ($input['title'] ?? '')),
            'body' => flow_copy_core() ? flow_notes_team_clean((string) ($input['body'] ?? '')) : (string) ($input['body'] ?? ''),
            'section' => $input['section'] ?? 'faltnoteringar',
            'event_at' => $event,
            'event_end' => $input['event_end'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
            'photos' => [],
        ]);
        $data['notes'][] = $row;
        return flow_notes_public($row);
    });
}

function flow_notes_update(int $id, array $input): array
{
    if ($id <= 0) {
        throw new InvalidArgumentException('Anteckningen saknas.');
    }
    if (flow_copy_core()) {
        return flow_notes_team_update($id, $input);
    }
    return flow_notes_mutate(static function (array &$data) use ($id, $input): array {
        foreach ($data['notes'] as $i => $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) !== $id) {
                continue;
            }
            $cur = flow_notes_normalize($row);
            if (array_key_exists('title', $input)) {
                $cur['title'] = trim((string) $input['title']);
            }
            if (array_key_exists('body', $input)) {
                $body = (string) $input['body'];
                if (function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') > 50000 : strlen($body) > 50000) {
                    throw new InvalidArgumentException('Anteckningen är för lång.');
                }
                $cur['body'] = $body;
            }
            if (array_key_exists('section', $input)) {
                $cur['section'] = flow_notes_normalize_section((string) $input['section']);
            }
            if (array_key_exists('event_at', $input)) {
                $parsed = flow_notes_parse_local($input['event_at'] ?? null);
                if ($parsed !== null) {
                    $cur['event_at'] = $parsed;
                }
            }
            if (array_key_exists('event_end', $input)) {
                $cur['event_end'] = flow_notes_parse_local($input['event_end'] ?? null);
            }
            $cur['updated_at'] = flow_now();
            $data['notes'][$i] = $cur;
            return flow_notes_public($cur);
        }
        throw new InvalidArgumentException('Anteckningen saknas.');
    });
}

function flow_notes_delete(int $id): void
{
    if ($id <= 0) {
        throw new InvalidArgumentException('Anteckningen saknas.');
    }
    if (flow_copy_core()) { // kunder: papperskorgen, inget raderas
        flow_notes_team_trash($id, true);

        return;
    }
    if (!flow_notes_ensure()) {
        throw new RuntimeException('Kunde inte spara anteckningen.');
    }
    $pdo = flow_notes_store_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Kunde inte spara anteckningen.');
    }
    $photos = flow_notes_get($id)['photos'] ?? [];
    flow_notes_store_delete_one($pdo, $id);
    foreach ([flow_notes_photos_dir(), flow_public_data_dir() . '/notes-photos'] as $base) {
        $dir = $base . '/' . $id;
        if (!is_dir($dir)) {
            continue;
        }
        foreach ($photos as $photo) { // bara egna bilder: en kunds anteckning med samma id delar mappen
            foreach (['png', 'jpg', 'webp'] as $ext) {
                if (is_file($dir . '/' . $photo['id'] . '.' . $ext)) {
                    @unlink($dir . '/' . $photo['id'] . '.' . $ext);
                }
            }
        }
        @rmdir($dir); // lyckas bara när mappen är tom
    }
}

function flow_notes_photo_ext(array $file): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE || !isset($file['tmp_name']) || !is_string($file['tmp_name']) || $file['tmp_name'] === '') {
        throw new InvalidArgumentException('Ingen bild vald.');
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Bilden är för stor (max 8 MB).');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Kunde inte läsa bilden.');
    }
    $tmp = $file['tmp_name'];
    if (!is_uploaded_file($tmp) && PHP_SAPI !== 'cli') {
        throw new InvalidArgumentException('Kunde inte läsa bilden.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > FLOW_NOTES_MAX_BYTES) {
        throw new InvalidArgumentException('Bilden är för stor (max 8 MB).');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmp);
    $ext = FLOW_NOTES_TYPES[$mime] ?? null;
    if ($ext === null) {
        throw new InvalidArgumentException('Bilden ska vara png, jpg eller webp.');
    }
    $info = @getimagesize($tmp);
    if (!is_array($info)) {
        throw new InvalidArgumentException('Bilden ska vara png, jpg eller webp.');
    }
    return $ext;
}

/** Bildlagringen i S3 (docs/hetzner-s3.md). Null för Flow, i öppna demon och när S3 är av: då gäller lokal disk. */
function flow_notes_s3_storage(): ?FlowObjectStorage
{
    if (!flow_copy_core()) {
        return null;
    }
    require_once dirname(__DIR__) . '/inkorg/bilaga_s3.php';

    return flow_inkorg_s3_storage();
}

/** @return array{key:string, size:int, sha256:string}|null null = inte sparad, använd lokal disk */
function flow_notes_s3_save(int $id, string $tmp): ?array
{
    $storage = flow_notes_s3_storage();
    $bytes = $storage !== null ? (string) @file_get_contents($tmp, false, null, 0, FLOW_NOTES_MAX_BYTES + 1) : '';
    if ($storage === null || $bytes === '' || strlen($bytes) > FLOW_NOTES_MAX_BYTES) {
        return null;
    }
    flow_pdo_release_if_idle(); // ingen databasanslutning under uppladdningen
    try {
        $key = $storage->newKey('notes', (string) $id);
        if ($storage->put($key, $bytes)) {
            return ['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
    } catch (Throwable) {
    }
    error_log('Anteckningsbild: sparades inte i S3, lokal disk används');

    return null;
}

/**
 * Bilden ur S3 för en anteckning i den inloggade kunden. Storlek, sha256 och bildtyp måste stämma.
 *
 * @return array{state:'ok'|'missing'|'down', bytes:string, mime:string}
 */
function flow_notes_s3_read(int $id, string $photoId): array
{
    $out = ['state' => 'missing', 'bytes' => '', 'mime' => ''];
    $ref = null;
    foreach (flow_notes_load()['notes'] as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $id) {
            $ref = array_column(flow_notes_normalize($row)['photos'], null, 'id')[$photoId]['s3'] ?? null;
            break;
        }
    }
    if ($ref === null) {
        return $out;
    }
    $storage = flow_notes_s3_storage();
    if ($storage === null) {
        return ['state' => 'down'] + $out;
    }
    $key = (string) ($ref['key'] ?? '');
    if (!$storage->keyOk($key)) {
        error_log('Anteckningsbild: ogiltig S3-nyckel avvisad');

        return $out;
    }
    flow_request_release(); // sidans bilder hämtas samtidigt: håll varken sessionslås eller databas under tiden
    try {
        $got = $storage->get($key, FLOW_NOTES_MAX_BYTES);
    } catch (Throwable) {
        $got = ['state' => 'down', 'bytes' => ''];
    }
    if ($got['state'] === 'ok') {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($got['bytes']);
        if (strlen($got['bytes']) === (int) ($ref['size'] ?? -1) && hash_equals((string) ($ref['sha256'] ?? ''), hash('sha256', $got['bytes'])) && isset(FLOW_NOTES_TYPES[$mime])) {
            return ['state' => 'ok', 'bytes' => $got['bytes'], 'mime' => $mime];
        }
        $got['state'] = 'missing';
    }
    error_log('Anteckningsbild: ' . ($got['state'] === 'down' ? 'S3 svarar inte' : 'saknas eller är trasig i S3'));

    return ['state' => $got['state']] + $out;
}

function flow_notes_add_photo(int $id, array $file): array
{
    if ($id <= 0 || flow_notes_get($id) === null) {
        throw new InvalidArgumentException('Anteckningen saknas.');
    }
    $ext = flow_notes_photo_ext($file);
    $pid = bin2hex(random_bytes(8));
    $tmp = (string) $file['tmp_name'];
    $s3 = flow_notes_s3_save($id, $tmp);
    $dest = $tmp;
    if ($s3 === null) {
        $dir = flow_notes_photos_dir() . '/' . $id;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Kunde inte spara bilden.');
        }
        $dest = $dir . '/' . $pid . '.' . $ext;
        $moved = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, $dest) : @rename($tmp, $dest);
        if (!$moved && is_file($tmp)) {
            $moved = @copy($tmp, $dest);
        }
        if (!$moved || !is_file($dest)) {
            throw new RuntimeException('Kunde inte spara bilden.');
        }
    }
    $name = trim((string) ($file['name'] ?? ''));
    if ($name === '') {
        $name = 'bild.' . $ext;
    }
    $name = preg_replace('/[^\w.\-]+/u', '_', $name) ?: ('bild.' . $ext);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $photo = [
        'id' => $pid,
        'name' => $name,
        'mime' => (string) ($finfo->file($dest) ?: 'image/jpeg'),
        'size' => (int) filesize($dest),
    ] + ($s3 !== null ? ['s3' => $s3] : []);
    $add = static function (array &$data) use ($id, $photo): array {
        foreach ($data['notes'] as $i => $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) !== $id) {
                continue;
            }
            $cur = flow_notes_normalize($row);
            if (flow_copy_core()) {
                $cur = flow_notes_team_touch($cur);
            }
            if (count($cur['photos']) >= FLOW_NOTES_MAX_PHOTOS) {
                throw new InvalidArgumentException('Högst 20 bilder per anteckning.');
            }
            $cur['photos'][] = $photo;
            $cur['updated_at'] = flow_now();
            $data['notes'][$i] = $cur;
            return flow_notes_public($cur);
        }
        throw new InvalidArgumentException('Anteckningen saknas.');
    };
    try {
        return flow_notes_mutate($add);
    } catch (InvalidArgumentException $e) { // nekad (full, slängd eller borta): inget pekar på objektet vi nyss skrev
        if ($s3 !== null) {
            try {
                flow_notes_s3_storage()?->delete($s3['key']);
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

function flow_notes_delete_photo(int $id, string $photoId): array
{
    if ($id <= 0 || !preg_match('/^[a-f0-9]{16}$/', $photoId)) {
        throw new InvalidArgumentException('Bilden saknas.');
    }
    $row = flow_notes_mutate(static function (array &$data) use ($id, $photoId): array {
        foreach ($data['notes'] as $i => $note) {
            if (!is_array($note) || (int) ($note['id'] ?? 0) !== $id) {
                continue;
            }
            $cur = flow_notes_normalize($note);
            if (flow_copy_core()) { // bilden döljs, filen ligger kvar
                $cur = flow_notes_team_touch($cur);
                $cur['removed_photos'] = array_merge($cur['removed_photos'] ?? [], array_values(array_filter($cur['photos'], static fn (array $p): bool => $p['id'] === $photoId)));
            }
            $kept = [];
            $found = false;
            foreach ($cur['photos'] as $photo) {
                if ($photo['id'] === $photoId) {
                    $found = true;
                    continue;
                }
                $kept[] = $photo;
            }
            if (!$found) {
                throw new InvalidArgumentException('Bilden saknas.');
            }
            $cur['photos'] = $kept;
            $cur['updated_at'] = flow_now();
            $data['notes'][$i] = $cur;
            return flow_notes_public($cur);
        }
        throw new InvalidArgumentException('Anteckningen saknas.');
    });
    if (flow_copy_core()) {
        return $row;
    }
    foreach ([flow_notes_photos_dir(), flow_public_data_dir() . '/notes-photos'] as $base) {
        foreach (['png', 'jpg', 'webp'] as $ext) {
            $path = $base . '/' . $id . '/' . $photoId . '.' . $ext;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
    return $row;
}

function flow_notes_import_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];
    return !($dry === 0 || $dry === '0' || $dry === false);
}
