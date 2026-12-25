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
 * Regler för sidodokumenten: import en gång, sammanslagning, lås och skrivning.
 * Ingen SQL. Anropar repositoryt och filporten. Nätporten anropas inte.
 */

function flow_inkorg_side_sql(): bool
{
    if (array_key_exists('_FLOW_INKORG_SIDE_SQL', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_INKORG_SIDE_SQL'];
    }
    $on = function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql();
    $GLOBALS['_FLOW_INKORG_SIDE_SQL'] = $on;

    return $on;
}

function flow_inkorg_side_pdo(): ?PDO
{
    if (!function_exists('flow_inkorg_store_pdo')) {
        return null;
    }
    $pdo = flow_inkorg_store_pdo();

    return $pdo instanceof PDO ? $pdo : null;
}

/** @return list<string> */
function flow_inkorg_side_names(): array
{
    return ['auto-send-cap', 'branch-offer-sends', 'quote-preview', 'hs-uncertain-open', 'rebook-log', 'settings.json', 'rules.json'];
}

function flow_inkorg_side_path(string $name): string
{
    $file = match ($name) {
        'auto-send-cap' => 'auto-send-cap.json',
        'branch-offer-sends' => 'branch-offer-sends.json',
        'quote-preview' => 'quote-preview.json',
        'hs-uncertain-open' => 'hs-uncertain-open.json',
        'rebook-log' => 'rebook-log.json',
        'settings.json' => 'settings.json',
        'rules.json' => 'rules.json',
        'corrections' => 'corrections.jsonl',
        default => '',
    };
    if ($file === '' || !function_exists('flow_inkorg_dir')) {
        throw new InvalidArgumentException('Okänd sidolagring.');
    }

    return flow_inkorg_dir() . '/' . $file;
}

/** @return array<string, mixed> */
function flow_inkorg_side_empty(string $name): array
{
    return match ($name) {
        'auto-send-cap', 'branch-offer-sends' => ['sends' => []],
        'quote-preview' => ['thread' => '', 'text' => '', 'at' => '', 'by_thread' => []],
        'hs-uncertain-open' => ['facts' => []],
        'rebook-log' => ['done' => []],
        'settings.json', 'rules.json' => [],
        default => throw new InvalidArgumentException('Okänd sidolagring.'),
    };
}

function flow_inkorg_side_ensure(PDO $pdo): void
{
    SideRepository::on($pdo)->ensure();
}

/**
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function flow_inkorg_side_transaction(PDO $pdo, callable $fn): mixed
{
    return flow_pdo_transaction($pdo, $fn);
}

/**
 * JSON som ännu inte importerats. null = filen finns men går inte att läsa.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_side_json_doc(string $name): ?array
{
    // data/inkorg/ är kund 1:s filer. En annan (eller okänd) kund börjar tom och läser aldrig filen.
    try {
        $own = flow_tenant_param() === 1;
    } catch (Throwable) {
        $own = false;
    }
    if (!$own) {
        return flow_inkorg_side_empty($name);
    }
    $path = flow_inkorg_side_path($name);
    if (!is_file($path)) {
        return flow_inkorg_side_empty($name);
    }
    $raw = flow_inkorg_side_files()->read($path);
    if ($raw === false) {
        return null;
    }
    if (trim($raw) === '') {
        return flow_inkorg_side_empty($name);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }

    return $data;
}

/**
 * @param array<string, mixed> $base
 * @param array<string, mixed> $over
 * @return array<string, mixed>
 */
function flow_inkorg_side_merge(string $name, array $base, array $over): array
{
    if ($name === 'auto-send-cap' || $name === 'branch-offer-sends') {
        $seen = [];
        $sends = [];
        foreach (array_merge((array) ($base['sends'] ?? []), (array) ($over['sends'] ?? [])) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = json_encode($row);
            if (!is_string($key) || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $sends[] = $row;
        }

        return ['sends' => $sends];
    }
    if ($name === 'hs-uncertain-open') {
        $facts = is_array($base['facts'] ?? null) ? $base['facts'] : [];
        foreach ((array) ($over['facts'] ?? []) as $id => $row) {
            if (is_array($row)) {
                $facts[(string) $id] = $row;
            }
        }

        return ['facts' => $facts];
    }
    if ($name === 'rebook-log') {
        $done = is_array($base['done'] ?? null) ? $base['done'] : [];
        foreach ((array) ($over['done'] ?? []) as $id => $row) {
            if (is_array($row)) {
                $done[(string) $id] = $row;
            }
        }

        return ['done' => $done];
    }
    if ($name === 'quote-preview') {
        $slots = [];
        $lastTid = '';
        $lastText = '';
        $lastAt = '';
        foreach ([$base, $over] as $doc) {
            foreach ((array) ($doc['by_thread'] ?? []) as $id => $slot) {
                if (!is_array($slot)) {
                    continue;
                }
                $id = (string) $id;
                if ($id === '') {
                    continue;
                }
                $slots[$id] = [
                    'text' => (string) ($slot['text'] ?? ''),
                    'at' => (string) ($slot['at'] ?? ''),
                ];
            }
            $tid = trim((string) ($doc['thread'] ?? ''));
            if ($tid === '') {
                continue;
            }
            $lastTid = $tid;
            $lastText = (string) ($doc['text'] ?? '');
            $lastAt = (string) ($doc['at'] ?? '');
            if (!isset($slots[$tid])) {
                $slots[$tid] = ['text' => $lastText, 'at' => $lastAt];
            }
        }
        if ($lastTid === '' && $slots !== []) {
            $lastTid = (string) array_key_last($slots);
            $lastText = (string) ($slots[$lastTid]['text'] ?? '');
            $lastAt = (string) ($slots[$lastTid]['at'] ?? '');
        }

        return [
            'by_thread' => $slots,
            'thread' => $lastTid,
            'text' => $lastText,
            'at' => $lastAt,
        ];
    }
    if ($name === 'settings.json' || $name === 'rules.json') {
        return $over !== [] ? $over : $base;
    }
    throw new InvalidArgumentException('Okänd sidolagring.');
}

/** @return array{doc: array<string, mixed>, imported: bool} */
function flow_inkorg_side_lock(PDO $pdo, string $name): array
{
    if (!in_array($name, flow_inkorg_side_names(), true)) {
        throw new InvalidArgumentException('Okänd sidolagring.');
    }
    $empty = flow_inkorg_side_empty($name);
    $encoded = json_encode($empty);
    if (!is_string($encoded)) {
        throw new RuntimeException($name . ' kunde inte sparas.');
    }
    $row = SideRepository::on($pdo)->lock($name, $encoded);
    if ($row === null) {
        return ['doc' => $empty, 'imported' => false];
    }
    $doc = json_decode($row['payload'], true);

    return [
        'doc' => is_array($doc) ? $doc : $empty,
        'imported' => $row['imported'] === 1,
    ];
}

/** @param array<string, mixed> $doc */
function flow_inkorg_side_save(PDO $pdo, string $name, array $doc, int $imported): void
{
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException($name . ' kunde inte sparas.');
    }
    flow_inkorg_side_forget($name);
    $imported = $imported === 1 ? 1 : 0;
    $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'][$name] = $imported === 1;
    SideRepository::on($pdo)->save($name, $json, $imported);
}

function flow_inkorg_side_forget(string $name): void
{
    if (isset($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) && is_array($GLOBALS['_FLOW_INKORG_SIDE_PEEK'])) {
        unset($GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$name . '|0'], $GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$name . '|1']);
    }
    if (isset($GLOBALS['_FLOW_INKORG_JSON_MEM']) && is_array($GLOBALS['_FLOW_INKORG_JSON_MEM'])) {
        unset($GLOBALS['_FLOW_INKORG_JSON_MEM'][$name]);
    }
}

function flow_inkorg_side_pdo_ready(bool $allowWithoutStorage = false): PDO
{
    if (!$allowWithoutStorage && !flow_inkorg_side_sql()) {
        throw new RuntimeException('SQL saknas.');
    }
    $pdo = flow_inkorg_side_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('SQL saknas.');
    }
    flow_inkorg_side_ensure($pdo);

    return $pdo;
}

/**
 * Första anropet kopierar JSON in i SQL innan dokumentet lämnas tillbaka.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_side_doc(string $name, bool $allowWithoutStorage = false): array
{
    return flow_inkorg_side_update($name, static function (array $doc): array {
        return [$doc, $doc];
    }, $allowWithoutStorage);
}

/**
 * Läser ett dokument utan att skriva om en redan importerad rad.
 * Första gången, när imported inte är 1, kopieras JSON in som side_doc.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_side_peek(string $name, bool $allowWithoutStorage = false): array
{
    $key = $name . '|' . ($allowWithoutStorage ? '1' : '0');
    if (isset($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) && is_array($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) && array_key_exists($key, $GLOBALS['_FLOW_INKORG_SIDE_PEEK'])) {
        $cached = $GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$key];

        return is_array($cached) ? $cached : flow_inkorg_side_empty($name);
    }
    $imported = null;
    if (isset($GLOBALS['_FLOW_INKORG_SIDE_IMPORTED']) && is_array($GLOBALS['_FLOW_INKORG_SIDE_IMPORTED']) && array_key_exists($name, $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'])) {
        $imported = (bool) $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'][$name];
    }
    $pdo = flow_inkorg_side_pdo_ready($allowWithoutStorage);
    $repo = SideRepository::on($pdo);
    if ($imported === true) {
        $payload = $repo->payload($name);
        if ($payload !== false) {
            $doc = json_decode($payload, true);
            $doc = is_array($doc) ? $doc : flow_inkorg_side_empty($name);
            if (!isset($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) || !is_array($GLOBALS['_FLOW_INKORG_SIDE_PEEK'])) {
                $GLOBALS['_FLOW_INKORG_SIDE_PEEK'] = [];
            }
            $GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$key] = $doc;

            return $doc;
        }
        $imported = false;
        $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'][$name] = false;
    }
    if ($imported !== false) {
        $row = $repo->row($name);
        if ($row !== null && $row['imported'] === 1) {
            $doc = json_decode($row['payload'], true);
            $doc = is_array($doc) ? $doc : flow_inkorg_side_empty($name);
            $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'][$name] = true;
            if (!isset($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) || !is_array($GLOBALS['_FLOW_INKORG_SIDE_PEEK'])) {
                $GLOBALS['_FLOW_INKORG_SIDE_PEEK'] = [];
            }
            $GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$key] = $doc;

            return $doc;
        }
    }
    $doc = flow_inkorg_side_doc($name, $allowWithoutStorage);
    $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'][$name] = true;
    if (!isset($GLOBALS['_FLOW_INKORG_SIDE_PEEK']) || !is_array($GLOBALS['_FLOW_INKORG_SIDE_PEEK'])) {
        $GLOBALS['_FLOW_INKORG_SIDE_PEEK'] = [];
    }
    $GLOBALS['_FLOW_INKORG_SIDE_PEEK'][$key] = $doc;

    return $doc;
}

/**
 * @template T
 * @param callable(array<string, mixed>): array{0:T,1:array<string, mixed>} $fn
 * @return T
 */
function flow_inkorg_side_update(string $name, callable $fn, bool $allowWithoutStorage = false): mixed
{
    $pdo = flow_inkorg_side_pdo_ready($allowWithoutStorage);

    return flow_inkorg_side_transaction($pdo, static function (PDO $pdo) use ($name, $fn): mixed {
        $state = flow_inkorg_side_lock($pdo, $name);
        $doc = $state['doc'];
        if (!$state['imported']) {
            $json = flow_inkorg_side_json_doc($name);
            if ($json === null) {
                throw new RuntimeException($name . ' går inte att läsa.');
            }
            $doc = flow_inkorg_side_merge($name, $doc, $json);
        }
        [$out, $new] = $fn($doc);
        if (!is_array($new)) {
            throw new RuntimeException($name . ' kunde inte sparas.');
        }
        flow_inkorg_side_save($pdo, $name, $new, 1);

        return $out;
    });
}

/**
 * Samma yta som flow_inkorg_locked för settings.json och rules.json.
 * $fn får dokumentet (tom array om det saknas) och returnerar [ut, nytt].
 * null som nytt betyder att mutationen inte sparas. Första importen från
 * JSON-filen skrivs ändå, så imported blir 1.
 *
 * @template T
 * @param callable(?array<string, mixed>): array{0:T,1:?array<string, mixed>} $fn
 * @return T
 */
function flow_inkorg_side_locked(string $name, callable $fn): mixed
{
    $pdo = flow_inkorg_side_pdo_ready();

    return flow_inkorg_side_transaction($pdo, static function (PDO $pdo) use ($name, $fn): mixed {
        $state = flow_inkorg_side_lock($pdo, $name);
        $doc = $state['doc'];
        $imported = $state['imported'];
        if ($name === 'settings.json' && $imported && function_exists('flow_inkorg_settings_doc')) {
            if (function_exists('flow_inkorg_side_forget')) {
                flow_inkorg_side_forget($name);
            }
            $shared = flow_inkorg_settings_doc();
            if (is_array($shared)) {
                $doc = $shared;
            }
        }
        if (!$imported) {
            $json = flow_inkorg_side_json_doc($name);
            if ($json === null) {
                throw new RuntimeException($name . ' går inte att läsa.');
            }
            $doc = flow_inkorg_side_merge($name, $doc, $json);
        }
        [$out, $new] = $fn($doc);
        if ($new === null) {
            if (!$imported) {
                flow_inkorg_side_save($pdo, $name, $doc, 1);
            }

            return $out;
        }
        if (!is_array($new)) {
            throw new RuntimeException($name . ' kunde inte sparas.');
        }
        flow_inkorg_side_save($pdo, $name, $new, 1);

        return $out;
    });
}

/**
 * Läser hs-uncertain-open. Första gången kopieras JSON in.
 * En redan importerad rad läses utan att skrivas om.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_side_hs_read_stored(bool $allowWithoutStorage = false): array
{
    $pdo = flow_inkorg_side_pdo_ready($allowWithoutStorage);
    $row = SideRepository::on($pdo)->row('hs-uncertain-open');
    if ($row !== null && $row['imported'] === 1) {
        $doc = json_decode($row['payload'], true);

        return is_array($doc) ? $doc : flow_inkorg_side_empty('hs-uncertain-open');
    }

    return flow_inkorg_side_doc('hs-uncertain-open', $allowWithoutStorage);
}

/**
 * Skriver ett importerat sidodokument tillbaka till JSON-filen.
 * Används vid rollback (data_backend=json / inkorg_storage=json) så att
 * filen får SQL-lägets innehåll innan JSON-vägen tar över.
 */
function flow_inkorg_side_export_stored(string $name): bool
{
    $pdo = flow_inkorg_side_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    flow_inkorg_side_ensure($pdo);
    $row = SideRepository::on($pdo)->row($name);
    if ($row === null || $row['imported'] !== 1) {
        return false;
    }
    $doc = json_decode($row['payload'], true);
    if (!is_array($doc)) {
        throw new RuntimeException($name . ' går inte att exportera.');
    }
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json) || $json === '') {
        throw new RuntimeException($name . ' går inte att exportera.');
    }
    $path = flow_inkorg_side_path($name);
    if (!flow_inkorg_side_files()->write($path, $json)) {
        throw new RuntimeException($name . ' går inte att exportera.');
    }

    return true;
}

function flow_inkorg_side_correction_store(string $line): void
{
    $line = rtrim($line, "\r\n");
    if ($line === '') {
        return;
    }
    $pdo = flow_inkorg_side_pdo_ready();
    flow_inkorg_side_transaction($pdo, static function (PDO $pdo) use ($line): void {
        $repo = SideRepository::on($pdo);
        if (!$repo->flagImported('corrections')) {
            $path = flow_inkorg_side_path('corrections');
            $have = [];
            foreach ($repo->correctionLines() as $oldLine) {
                $have[$oldLine] = true;
            }
            if (is_file($path)) {
                $raw = flow_inkorg_side_files()->read($path);
                if ($raw === false) {
                    throw new RuntimeException('corrections går inte att läsa.');
                }
                foreach (preg_split("/\r?\n/", $raw) ?: [] as $old) {
                    $old = rtrim((string) $old, "\r\n");
                    if ($old === '' || isset($have[$old])) {
                        continue;
                    }
                    $repo->insertCorrection($old);
                    $have[$old] = true;
                }
            }
            $repo->flagSet('corrections');
        }
        $repo->insertCorrection($line);
    });
}
