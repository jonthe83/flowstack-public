<?php

declare(strict_types=1);

/**
 * Kontakter, CSV-import: uppladdning och parsning av en fil. Allt i filen är otillförlitligt.
 * Inget skrivs till disk (filen flyttas aldrig). Ingen tenant läses ur filen.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const FLOW_KONTAKTER_CSV_MAX_BYTES = 2097152;
const FLOW_KONTAKTER_CSV_MAX_ROWS = 5000;
const FLOW_KONTAKTER_CSV_MAX_COLS = 40;
const FLOW_KONTAKTER_CSV_MAX_CELL = 2000;

/** Tar bort formelskyddet som exporten lägger före = + - @ (och tab/CR), så att en rundtur blir identisk. */
function flow_kontakter_csv_unshield(string $value): string
{
    if (preg_match('/^\'[=+\-@\t\r]/', $value) === 1) {
        return substr($value, 1);
    }

    return $value;
}

/** Formelskydd för export. Samma regel som utskicksrapporten. */
function flow_kontakter_csv_shield(string $value): string
{
    return $value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
}

/** @return array{ok:bool,error:string,delim:string,delim_label:string,enc:string,header:list<string>,rows:array<int,list<string>>} */
function flow_kontakter_csv_fail(string $error): array
{
    return ['ok' => false, 'error' => $error, 'delim' => ';', 'delim_label' => 'semikolon', 'enc' => 'UTF-8', 'header' => [], 'rows' => []];
}

/** Avgränsare: högst antal utanför citattecken i första raden. Oavgjort ger semikolon. */
function flow_kontakter_csv_detect_delim(string $s): string
{
    $count = [';' => 0, ',' => 0, "\t" => 0];
    $quoted = false;
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($c === '"') {
            $quoted = !$quoted;
        } elseif (!$quoted && ($c === "\n" || $c === "\r")) {
            break;
        } elseif (!$quoted && isset($count[$c])) {
            $count[$c]++;
        }
    }
    $best = ';';
    foreach ([',', "\t"] as $d) {
        if ($count[$d] > $count[$best]) {
            $best = $d;
        }
    }

    return $best;
}

/**
 * Parsar filens innehåll. Rader nycklas med radnummer i filen (rubriken är rad 1).
 *
 * @return array{ok:bool,error:string,delim:string,delim_label:string,enc:string,header:list<string>,rows:array<int,list<string>>}
 */
function flow_kontakter_csv_parse_string(string $raw): array
{
    if (strlen($raw) > FLOW_KONTAKTER_CSV_MAX_BYTES) {
        return flow_kontakter_csv_fail('Filen är för stor (högst 2 MB).');
    }
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    $enc = 'UTF-8';
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $enc = 'Windows-1252';
    }
    $raw = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw);
    if (trim($raw) === '') {
        return flow_kontakter_csv_fail('Filen är tom.');
    }
    $delim = flow_kontakter_csv_detect_delim($raw);
    $labels = [';' => 'semikolon', ',' => 'komma', "\t" => 'tabb'];
    $fh = fopen('php://temp', 'r+');
    if ($fh === false) {
        return flow_kontakter_csv_fail('Filen kunde inte läsas.');
    }
    fwrite($fh, $raw);
    rewind($fh);
    $header = [];
    $rows = [];
    $lineNo = 0;
    while (($rec = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $lineNo++;
        if ($rec === [null] || trim(implode('', array_map(static fn ($v): string => (string) $v, $rec))) === '') {
            continue; // tom rad
        }
        if (count($rec) > FLOW_KONTAKTER_CSV_MAX_COLS) {
            fclose($fh);

            return flow_kontakter_csv_fail('För många kolumner (högst ' . FLOW_KONTAKTER_CSV_MAX_COLS . ').');
        }
        $cells = [];
        foreach ($rec as $v) {
            $v = flow_kontakter_csv_unshield(trim((string) $v));
            $cells[] = mb_substr($v, 0, FLOW_KONTAKTER_CSV_MAX_CELL, 'UTF-8');
        }
        if ($header === []) {
            $header = $cells;
            continue;
        }
        if (count($rows) >= FLOW_KONTAKTER_CSV_MAX_ROWS) {
            fclose($fh);

            return flow_kontakter_csv_fail('För många rader (högst ' . FLOW_KONTAKTER_CSV_MAX_ROWS . ').');
        }
        $rows[$lineNo] = array_pad(array_slice($cells, 0, count($header)), count($header), '');
    }
    fclose($fh);
    if ($header === [] || $rows === []) {
        return flow_kontakter_csv_fail('Filen har ingen datarad.');
    }

    return ['ok' => true, 'error' => '', 'delim' => $delim, 'delim_label' => $labels[$delim], 'enc' => $enc, 'header' => $header, 'rows' => $rows];
}

/**
 * Uppladdad fil (en post ur $_FILES). $requireUploaded=false är bara till för tester.
 *
 * @param array<string, mixed> $file
 * @return array{ok:bool,error:string,delim:string,delim_label:string,enc:string,header:list<string>,rows:array<int,list<string>>}
 */
function flow_kontakter_csv_parse(array $file, bool $requireUploaded = true): array
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return flow_kontakter_csv_fail('Filen är för stor (högst 2 MB).');
    }
    if ($err !== UPLOAD_ERR_OK) {
        return flow_kontakter_csv_fail('Välj en CSV-fil att ladda upp.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || ($requireUploaded && !is_uploaded_file($tmp))) {
        return flow_kontakter_csv_fail('Välj en CSV-fil att ladda upp.');
    }
    if ($size > FLOW_KONTAKTER_CSV_MAX_BYTES) {
        return flow_kontakter_csv_fail('Filen är för stor (högst 2 MB).');
    }
    $raw = file_get_contents($tmp, false, null, 0, FLOW_KONTAKTER_CSV_MAX_BYTES + 1);

    return flow_kontakter_csv_parse_string($raw === false ? '' : $raw);
}
