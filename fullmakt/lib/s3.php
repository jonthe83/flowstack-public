<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * E-signeringens och fullmakternas PDF:er i privat S3 (docs/hetzner-s3.md). Dokumentets payload får s3_original och s3_signed =
 * {key, size, sha256}. Filen skrivs alltid först på disk och kopieras sedan hit; saknas den på disk hämtas den härifrån.
 * Är S3 av eller nere gäller disken ensam. Inget här skriver över eller tar bort en fil på disk, och inget kastar.
 */

/** Uppladdningen avbryts senast då, och aldrig senare än Inkorgens gräns räknat från requestens start: Loopia dödar PHP vid 17–25 s och signeringen ska hinna sparas efteråt. */
const FULLMAKT_S3_SECONDS = 6;
/** Så gammal ska en anteckning vara innan den prövas: requesten som laddade upp är då säkert klar. */
const FULLMAKT_S3_STRAY_SECONDS = 300;

/** Null när S3 är av: ingen nyckelfil, öppen demo, okänd kund eller FLOW-appen inte laddad. */
function fullmakt_s3_storage(): ?FlowObjectStorage
{
    if (!function_exists('flow_data_dir') || !function_exists('flow_tenant_param')) {
        return null;
    }
    require_once dirname(__DIR__, 2) . '/src/inkorg/bilaga_s3.php';

    return flow_inkorg_s3_storage();
}

/**
 * Laddar upp en PDF. Dokumentets token öppnar signeringen och finns därför aldrig i nyckeln, bara en hash av den.
 *
 * @param 's3_original'|'s3_signed' $field
 * @param array<string, mixed> $doc
 * @return array{key:string, size:int, sha256:string}|null referensen som sparas i $doc[$field]
 */
function fullmakt_s3_save(string $token, string $field, array $doc, string $bytes): ?array
{
    $storage = $bytes !== '' ? fullmakt_s3_storage() : null;
    if ($storage === null) {
        return null;
    }
    $area = !empty($doc['esign']) || !empty($doc['esign_v2']) ? 'esign' : 'fullmakt';
    $now = microtime(true);
    $started = $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] ?? (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? $now : ($_SERVER['REQUEST_TIME_FLOAT'] ?? $now));
    $until = min($now + FULLMAKT_S3_SECONDS, (float) $started + FLOW_INKORG_S3_SENT_WALL_SECONDS);
    try {
        $key = $storage->newKey($area, $field === 's3_signed' ? 'signed' : 'original', substr(hash('sha256', $token), 0, 32));
        // Före uppladdningen: S3 kan ha sparat filen även om svaret uteblir eller PHP dör innan referensen är sparad.
        $note = json_encode(['token' => $token, 'field' => $field, 'key' => $key]);
        if (file_put_contents(fullmakt_slot(fullmakt_s3_stray_prefix() . hash('sha256', $key) . '.json'), $note, LOCK_EX) === false) {
            error_log('fullmakt: S3-uppladdningen kunde inte antecknas för städning');
        }
        if ($storage->put($key, $bytes, $until)) {
            return ['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
    } catch (Throwable) {
    }
    error_log('fullmakt: PDF sparades inte i S3, filen finns på disk');

    return null;
}

/**
 * Dokumentet direkt ur lagret, utan cache: anropas även mitt i en signering, där en cachad rad skulle bli inaktuell.
 * Null när dokumentet saknas, false när lagret inte gick att läsa.
 *
 * @return array<string, mixed>|false|null
 */
function fullmakt_s3_doc(string $token): array|false|null
{
    if (!fullmakt_sql_active()) {
        return fullmakt_read_json(fullmakt_signed_json_path($token)) ?? fullmakt_read_json(fullmakt_pending_path($token));
    }
    $found = FullmaktRepository::on(flow_data_pdo())->selectPayload($token);
    if (!$found['ok']) {
        return false;
    }
    $doc = json_decode((string) $found['raw'], true);

    return is_array($doc) ? $doc : null;
}

/**
 * Hämtar en PDF som saknas på disk och lägger den på sin vanliga plats. Storlek och sha256 måste stämma.
 *
 * @param 's3_original'|'s3_signed' $field
 */
function fullmakt_s3_restore(string $token, string $field, string $path): void
{
    try {
        $storage = $token !== '' ? fullmakt_s3_storage() : null;
        $doc = $storage !== null ? fullmakt_s3_doc($token) : null;
        $ref = is_array($doc) ? ($doc[$field] ?? null) : null;
        if (!is_array($ref)) {
            return;
        }
        $size = (int) ($ref['size'] ?? 0);
        $got = $storage->get((string) ($ref['key'] ?? ''), $size); // fel kunds nyckel kastar
        if ($got['state'] !== 'ok' || strlen($got['bytes']) !== $size || !hash_equals((string) ($ref['sha256'] ?? ''), hash('sha256', $got['bytes']))) {
            error_log('fullmakt: PDF kunde inte hämtas ur S3 (' . ($got['state'] === 'ok' ? 'trasig' : $got['state']) . ')');

            return;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $got['bytes'], LOCK_EX) !== $size || is_file($path) || !rename($tmp, $path)) {
            @unlink($tmp);

            return;
        }
        @chmod($path, 0640);
    } catch (Throwable $e) {
        error_log('fullmakt: PDF kunde inte hämtas ur S3 (' . get_class($e) . ')');
    }
}

/**
 * Tar bort S3-kopian som $doc[$field] pekar på. True även när det inte finns någon. False = finns kanske kvar, försök igen.
 *
 * @param array<string, mixed> $doc
 * @param 's3_original'|'s3_signed' $field
 */
function fullmakt_s3_delete(array $doc, string $field): bool
{
    if (!is_array($doc[$field] ?? null)) {
        return true;
    }
    try {
        return fullmakt_s3_storage()?->delete((string) ($doc[$field]['key'] ?? '')) ?? false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Städar en nyss uppladdad PDF som inget dokument pekar på (misslyckad eller förlorad signering). Går lagret inte att läsa
 * lämnas den kvar: hellre ett överblivet objekt än en sparad referens utan fil.
 *
 * @param array{key:string, size?:int, sha256?:string}|null $ref
 * @param 's3_original'|'s3_signed' $field
 * @return bool true när inget mer behöver göras
 */
function fullmakt_s3_drop_unused(string $token, string $field, ?array $ref): bool
{
    if ($ref === null) {
        return true;
    }
    try {
        $doc = fullmakt_s3_doc($token);
    } catch (Throwable) {
        return false;
    }
    if ($doc === false) {
        return false;
    }

    return ($doc[$field]['key'] ?? '') === $ref['key'] || fullmakt_s3_delete([$field => $ref], $field);
}

/** Datamappen kan delas av flera kunder, därför kundens id i filnamnet. */
function fullmakt_s3_stray_prefix(): string
{
    return 's3_uppladdningar/t' . flow_tenant_param() . '-';
}

/**
 * Går igenom antecknade uppladdningar. Pekar dokumentet på filen tas bara anteckningen bort, annars tas även objektet bort ur S3.
 * Svarar S3 eller databasen inte ligger anteckningen kvar till nästa körning.
 */
function fullmakt_s3_sweep_strays(int $limit = 20): void
{
    if (fullmakt_s3_storage() === null) {
        return;
    }
    foreach (glob(FULLMAKT_DATA . '/' . fullmakt_s3_stray_prefix() . '*.json') ?: [] as $file) {
        if ((int) @filemtime($file) > time() - FULLMAKT_S3_STRAY_SECONDS) {
            continue;
        }
        $note = fullmakt_read_json($file);
        if ($note === null) {
            continue;
        }
        if ($limit-- < 1 || !fullmakt_s3_drop_unused((string) $note['token'], (string) $note['field'], ['key' => (string) $note['key']])) {
            return;
        }
        @unlink($file);
    }
}
