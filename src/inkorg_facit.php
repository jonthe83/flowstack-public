<?php

declare(strict_types=1);

/**
 * Facit för Grok-klassning, per bolag, under data/.private/tenants/{id}/inkorg_facit/.
 * Filerna får aldrig checkas in. Innehållet är avidentifierat. Eval är bara läsning.
 */

/** @return list<string> */
function flow_inkorg_facit_companies(): array
{
    return ['hq', 'branch'];
}

function flow_inkorg_facit_dir(): string
{
    if (function_exists('flow_tenant_private_dir')) {
        return rtrim(flow_tenant_private_dir(), '/') . '/inkorg_facit';
    }

    return rtrim((string) (function_exists('flow_data_dir') ? flow_data_dir() : sys_get_temp_dir()), '/') . '/tenants/1/inkorg_facit';
}

function flow_inkorg_facit_path(string $company): string
{
    $company = flow_inkorg_facit_company_id($company);
    if ($company === '') {
        return '';
    }

    return flow_inkorg_facit_dir() . '/' . $company . '.json';
}

function flow_inkorg_facit_company_id(string $raw): string
{
    $raw = mb_strtolower(trim($raw));
    if (in_array($raw, ['branch', 'branch', 'filial'], true)) {
        return 'branch';
    }
    if (in_array($raw, ['hq', 'huvudkontor', 'flow'], true)) {
        return 'hq';
    }

    return '';
}

/** Bolag för ett mejl: uttryckligt fält, annars samma regler som learn_stats. */
function flow_inkorg_facit_company_of(array $msg): string
{
    $listed = (string) ($msg['company'] ?? $msg['brand'] ?? '');
    $source = (string) ($msg['source'] ?? $msg['mailbox_source'] ?? '');
    $mailbox = (string) ($msg['graph_mailbox'] ?? $msg['mailbox'] ?? '');
    $id = flow_inkorg_facit_company_id($listed);
    if ($id !== '') {
        return $id;
    }
    $toParts = [];
    foreach ((array) ($msg['to'] ?? []) as $item) {
        if (is_string($item) || is_numeric($item)) {
            $toParts[] = (string) $item;
            continue;
        }
        if (!is_array($item)) {
            continue;
        }
        foreach (['email', 'address'] as $k) {
            if (isset($item[$k]) && (is_string($item[$k]) || is_numeric($item[$k]))) {
                $toParts[] = (string) $item[$k];
            }
        }
    }
    $blob = mb_strtolower($source . ' ' . $mailbox . ' ' . implode(' ', $toParts));
    if (str_contains($blob, 'branch') || str_contains($blob, 'filial')) {
        return 'branch';
    }
    if (str_contains($blob, 'hq') || str_contains($blob, 'huvudkontor')) {
        return 'hq';
    }

    // Oklart bolag: inget facit, hellre än att gissa Huvudkontor.
    return '';
}

/**
 * Avidentifiera text till facit. Tar bort e-post, telefon, personnummer och typiska adresser.
 * Språk, produktord och struktur behålls.
 */
function flow_inkorg_facit_scrub(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $text = preg_replace('/https?:\/\/\S+/iu', '[url]', $text) ?? $text;
    $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', 'u@example.com', $text) ?? $text;
    $text = preg_replace('/\b(?:19|20)\d{6}[+\-\s]?\d{4}\b/u', '[personnummer]', $text) ?? $text;
    $text = preg_replace('/\b\d{6}[+\-\s]\d{4}\b/u', '[personnummer]', $text) ?? $text;
    $text = preg_replace('/\b(?:19|20)\d{8}\b/u', '[personnummer]', $text) ?? $text;
    $text = preg_replace('/(?<![\d])(?:(?:\+|00)\s*46|0)\s*\(?0?\)?\s*[1-9][\d\s\-]{6,11}(?!\d)/u', '[telefon]', $text) ?? $text;
    $text = preg_replace('/\b\d{3}\s?\d{2}\s+[\p{L}][\p{L}\-]*(?:\s+[\p{L}][\p{L}\-]*){0,2}\b/u', '123 45 Ort', $text) ?? $text;
    $text = preg_replace('/\b[\p{L}][\p{L}\-]+(?:gatan|vägen|väg|stigen|gränd|allén|torg|torget|plan|backen|gata)\s+\d+[A-Za-z]?\b/u', 'Gatan 1', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return mb_substr(trim($text), 0, 240);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>|null
 */
function flow_inkorg_facit_normalize_row(array $row, string $company): ?array
{
    $id = trim((string) ($row['id'] ?? ''));
    $label = trim((string) ($row['label'] ?? ''));
    $type = trim((string) ($row['type'] ?? ''));
    if ($type === '' && $label === 'skrap') {
        $type = 'Skräp';
    }
    if ($type !== '' && function_exists('flow_inkorg_type_new')) {
        $type = flow_inkorg_type_new($type);
    }
    if ($id === '' || $type === '') {
        return null;
    }
    // Avsändaren i facit är alltid en fast exempeladress. Namn och riktiga brevlådor sparas inte.
    $from = 'u@example.com';
    $out = [
        'id' => mb_substr($id, 0, 80),
        'company' => $company,
        'label' => mb_substr($label !== '' ? $label : ('typ:' . $type), 0, 80),
        'type' => mb_substr($type, 0, 80),
        'from' => mb_substr($from, 0, 120),
        'subject' => flow_inkorg_facit_scrub((string) ($row['subject'] ?? '')),
        'snippet' => flow_inkorg_facit_scrub((string) ($row['snippet'] ?? '')),
        'held_out' => !empty($row['held_out']),
    ];
    foreach (['intent', 'product', 'seller'] as $key) {
        $val = trim((string) ($row[$key] ?? ''));
        if ($val !== '') {
            $out[$key] = flow_inkorg_facit_scrub($val);
        }
    }

    return $out;
}

/**
 * @return array{company: string, examples: list<array<string, mixed>>}
 */
function flow_inkorg_facit_load(string $company): array
{
    static $cache = [];
    $company = flow_inkorg_facit_company_id($company);
    $empty = ['company' => $company, 'examples' => []];
    if ($company === '') {
        return $empty;
    }
    $path = flow_inkorg_facit_path($company);
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return $empty;
    }
    clearstatcache(true, $path);
    $cacheKey = $path . ':' . (int) filemtime($path) . ':' . (int) filesize($path);
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $raw = json_decode((string) file_get_contents($path), true);
    if (!is_array($raw)) {
        return $empty;
    }
    $rows = [];
    $seen = [];
    foreach ((array) ($raw['examples'] ?? $raw) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $one = flow_inkorg_facit_normalize_row($row, $company);
        if ($one === null) {
            continue;
        }
        $rowId = (string) $one['id'];
        if (isset($seen[$rowId])) {
            continue;
        }
        $seen[$rowId] = true;
        $rows[] = $one;
    }

    $out = ['company' => $company, 'examples' => $rows];
    $cache[$cacheKey] = $out;

    return $out;
}

/**
 * Referensexempel till prompten för mejlets bolag. held_out räknas inte.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_facit_examples_for(array $msg, int $cap = 24): array
{
    $cap = max(1, min(24, $cap));
    $company = flow_inkorg_facit_company_of($msg);
    $all = [];
    foreach (flow_inkorg_facit_load($company)['examples'] as $row) {
        if (!empty($row['held_out'])) {
            continue;
        }
        $all[] = $row;
    }
    $spam = [];
    $pos = [];
    foreach ($all as $row) {
        $type = (string) ($row['type'] ?? '');
        $label = (string) ($row['label'] ?? '');
        if ($type === 'Skräp' || $label === 'skrap') {
            $spam[] = $row;
        } else {
            $pos[] = $row;
        }
    }
    $half = (int) max(1, floor($cap / 2));
    $out = array_merge(array_slice($spam, 0, $half), array_slice($pos, 0, $cap - min($half, count($spam))));

    return array_slice($out, 0, $cap);
}

/** @param array<string, mixed> $example */
function flow_inkorg_facit_prompt_line(array $example): string
{
    $text = function_exists('flow_inkorg_example_prompt_text')
        ? flow_inkorg_example_prompt_text($example)
        : (string) ($example['type'] ?? $example['label'] ?? '');

    return 'Från: ' . ($example['from'] ?? '') . ' | Rubrik: ' . ($example['subject'] ?? '') . ' | Utdrag: ' . ($example['snippet'] ?? '') . ' → ' . $text;
}

function flow_inkorg_facit_prompt_block(array $msg): string
{
    $ex = flow_inkorg_facit_examples_for($msg, 24);
    if ($ex === []) {
        return '';
    }
    $sys = "\n\nFacit per bolag, märkta exempel (följ dem, de väger tyngre än instruktionen):";
    foreach ($ex as $e) {
        $sys .= "\n- " . flow_inkorg_facit_prompt_line($e);
    }

    return $sys;
}

/**
 * inbox.facit_eval och inbox.facit_status. dry=1 är enda läget för eval. Skriver inte
 * och lämnar inget mejlinnehåll i svaret.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_facit_eval(array $in): array
{
    $base = [
        'ok' => false,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
    ];
    if ((string) ($in['dry'] ?? '') !== '1') {
        return $base + ['error' => 'facit_eval är bara läsning'];
    }
    $want = flow_inkorg_facit_company_id((string) ($in['company'] ?? ''));
    $companies = $want !== '' ? [$want] : flow_inkorg_facit_companies();
    $outCompanies = [];
    $totalN = 0;
    $totalHit = 0;
    $totalErr = 0;
    $byCat = [];
    foreach ($companies as $company) {
        $held = [];
        foreach (flow_inkorg_facit_load($company)['examples'] as $row) {
            if (!empty($row['held_out'])) {
                $held[] = $row;
            }
        }
        $n = 0;
        $hit = 0;
        $errors = 0;
        $cats = [];
        $misses = [];
        foreach ($held as $row) {
            $gold = (string) ($row['type'] ?? '');
            if ($gold === '') {
                continue;
            }
            $detail = flow_inkorg_facit_predict_detail($row);
            $pred = $detail['pred'];
            $ok = $pred !== '' && $pred === $gold;
            if (!$ok) {
                $misses[] = [
                    'id_hash' => substr(hash('sha256', (string) ($row['id'] ?? '')), 0, 12),
                    'gold' => $gold,
                    'pred' => $pred,
                    'source' => $detail['source'],
                    'rule' => $detail['rule'],
                ];
            }
            if ($pred === '') {
                $errors++;
                continue;
            }
            $n++;
            if ($ok) {
                $hit++;
            }
            if (!isset($cats[$gold])) {
                $cats[$gold] = ['n' => 0, 'hit' => 0];
            }
            $cats[$gold]['n']++;
            if ($ok) {
                $cats[$gold]['hit']++;
            }
        }
        ksort($cats);
        $pct = $n > 0 ? round(100 * $hit / $n, 1) : null;
        $outCompanies[$company] = [
            'n' => $n,
            'hit' => $hit,
            'errors' => $errors,
            'percent' => $pct,
            'by_category' => $cats,
            'examples' => count(array_filter(flow_inkorg_facit_load($company)['examples'], static fn (array $r): bool => empty($r['held_out']))),
            'held_out' => $n + $errors,
            'misses' => $misses,
        ];
        $totalN += $n;
        $totalHit += $hit;
        $totalErr += $errors;
        foreach ($cats as $type => $bag) {
            if (!isset($byCat[$type])) {
                $byCat[$type] = ['n' => 0, 'hit' => 0];
            }
            $byCat[$type]['n'] += $bag['n'];
            $byCat[$type]['hit'] += $bag['hit'];
        }
    }
    ksort($byCat);

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'dry' => 1,
        'n' => $totalN,
        'hit' => $totalHit,
        'errors' => $totalErr,
        'percent' => $totalN > 0 ? round(100 * $totalHit / $totalN, 1) : null,
        'by_category' => $byCat,
        'companies' => $outCompanies,
    ];
}

/** Antal exempel och held-out per bolag, utan innehåll. */
function flow_inkorg_facit_status(): array
{
    $companies = [];
    foreach (flow_inkorg_facit_companies() as $company) {
        $rows = flow_inkorg_facit_load($company)['examples'];
        $held = 0;
        $ex = 0;
        $types = [];
        foreach ($rows as $row) {
            if (!empty($row['held_out'])) {
                $held++;
            } else {
                $ex++;
            }
            $type = (string) ($row['type'] ?? '');
            if ($type !== '') {
                $types[$type] = (int) ($types[$type] ?? 0) + 1;
            }
        }
        ksort($types);
        $companies[$company] = [
            'examples' => $ex,
            'held_out' => $held,
            'types' => $types,
            'present' => is_file(flow_inkorg_facit_path($company)),
        ];
    }

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'companies' => $companies,
    ];
}

/**
 * inbox.facit_relabel: rättar typen på enskilda held-out-rader i den privata facitfilen.
 * Ändrar bara type och label. id, subject, snippet och held_out orörda. Inget mejl, ingen DB.
 * Skriver tillbaka till samma fil med LOCK_EX (ingen rename, ingen .bak). Skriver inget om inget ändrats.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_facit_relabel(array $in): array
{
    $fail = static fn (string $error): array => ['ok' => false, 'error' => $error, 'sent' => 0, 'would_send' => false];

    $company = flow_inkorg_facit_company_id((string) ($in['company'] ?? ''));
    if ($company === '') {
        return $fail('company måste vara hq eller branch');
    }
    if ((string) ($in['confirm'] ?? '') !== 'relabel') {
        return $fail('facit_relabel kräver confirm=relabel');
    }
    $changes = $in['changes'] ?? null;
    if (!is_array($changes) || $changes === []) {
        return $fail('changes saknas');
    }
    if (count($changes) > 20) {
        return $fail('högst 20 ändringar per anrop');
    }
    if (!function_exists('flow_inkorg_llm_accept_type')) {
        return $fail('typvalidering saknas');
    }

    /** @var array<string, string> $want id_hash => typ */
    $want = [];
    foreach ($changes as $change) {
        if (!is_array($change) || !is_string($change['id_hash'] ?? null) || !is_string($change['type'] ?? null)) {
            return $fail('ogiltig ändring');
        }
        $hash = strtolower(trim($change['id_hash']));
        if (preg_match('/^[0-9a-f]{12}$/', $hash) !== 1) {
            return $fail('id_hash måste vara 12 hextecken');
        }
        if (isset($want[$hash])) {
            return $fail('dubbel id_hash i changes');
        }
        $type = flow_inkorg_llm_accept_type(trim($change['type']));
        if ($type === '') {
            return $fail('ogiltig typ');
        }
        $want[$hash] = $type;
    }

    $path = flow_inkorg_facit_path($company);
    if ($path === '' || !is_file($path) || !is_readable($path) || !is_writable($path)) {
        return $fail('facit-filen saknas eller går inte att läsa och skriva');
    }
    // Läs och skriv via samma handle under LOCK_EX, så att läs–ändra–skriv inte racear.
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        return $fail('facit-filen saknas eller går inte att läsa och skriva');
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);

        return $fail('kunde inte låsa facit-filen');
    }
    try {
        rewind($fh);
        $json = json_decode((string) stream_get_contents($fh), true);
        if (!is_array($json)) {
            return $fail('facit-filen är inte giltig JSON');
        }
        $wrapped = isset($json['examples']) && is_array($json['examples']);
        if (!$wrapped && !array_is_list($json)) {
            return $fail('facit-filen har fel struktur');
        }
        $rows = $wrapped ? $json['examples'] : $json;

        $changed = [];
        $matched = [];
        $dirty = false;
        foreach ($rows as $i => $row) {
            if (!is_array($row) || !isset($row['id']) || !is_scalar($row['id']) || (string) $row['id'] === '') {
                continue;
            }
            $hash = substr(hash('sha256', (string) $row['id']), 0, 12);
            // Bara held-out-rader rättas här. Träningsexempel rörs inte.
            if (!isset($want[$hash]) || empty($row['held_out'])) {
                continue;
            }
            $to = $want[$hash];
            $label = $to === 'Skräp' ? 'skrap' : 'typ:' . $to;
            if (!isset($matched[$hash])) {
                $matched[$hash] = true;
                $changed[] = ['id_hash' => $hash, 'from' => (string) ($row['type'] ?? ''), 'to' => $to];
            }
            if (($row['type'] ?? null) !== $to || ($row['label'] ?? null) !== $label) {
                $rows[$i]['type'] = $to;
                $rows[$i]['label'] = $label;
                $dirty = true;
            }
        }

        // Skriv bara om något faktiskt ändrats.
        if ($dirty) {
            if ($wrapped) {
                $json['examples'] = $rows;
            } else {
                $json = $rows;
            }
            $out = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if (!is_string($out)) {
                return $fail('kunde inte skriva facit-filen');
            }
            rewind($fh);
            if (!ftruncate($fh, 0) || fwrite($fh, $out) !== strlen($out)) {
                return $fail('kunde inte skriva facit-filen');
            }
            fflush($fh);
        }

        return [
            'ok' => true,
            'sent' => 0,
            'would_send' => false,
            'applied' => count($matched),
            'not_found' => count($want) - count($matched),
            'changed' => $changed,
        ];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Manuell omklassning sparas som träningsrad (held_out=false) i bolagets facit.
 * Senaste rättningen per id vinner. Held-out-rader rörs aldrig. Svaret har aldrig text.
 *
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_facit_remember(array $msg, string $type): array
{
    $fail = static fn (string $error): array => ['ok' => false, 'error' => $error, 'sent' => 0, 'would_send' => false, 'written' => 0];

    $type = trim($type);
    $type = function_exists('flow_inkorg_llm_accept_type') ? flow_inkorg_llm_accept_type($type) : $type;
    if ($type === '' || $type === 'Oklassad') {
        return $fail('ogiltig typ');
    }
    if (!empty($msg['test'])) {
        return $fail('test');
    }
    $company = flow_inkorg_facit_company_of($msg);
    if ($company === '') {
        return $fail('oklart bolag');
    }
    $row = flow_inkorg_facit_normalize_row([
        'id' => (string) ($msg['id'] ?? ''),
        'type' => $type,
        'label' => $type === 'Skräp' ? 'skrap' : 'typ:' . $type,
        'subject' => (string) ($msg['subject'] ?? ''),
        'snippet' => (string) ($msg['snippet'] ?? $msg['body'] ?? ''),
        'held_out' => false,
    ], $company);
    if ($row === null) {
        return $fail('id saknas');
    }
    $row['held_out'] = false;
    $path = flow_inkorg_facit_path($company);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return $fail('kunde inte skapa facit-katalogen');
    }
    $isNew = !is_file($path);
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        return $fail('kunde inte öppna facit-filen');
    }
    if ($isNew) {
        @chmod($path, 0600);
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);

        return $fail('kunde inte låsa facit-filen');
    }
    try {
        rewind($fh);
        $raw = (string) stream_get_contents($fh);
        if (trim($raw) === '') {
            $json = ['company' => $company, 'examples' => []];
        } else {
            $json = json_decode($raw, true);
            if (!is_array($json)) {
                return $fail('facit-filen är inte giltig JSON');
            }
        }
        $wrapped = isset($json['examples']) && is_array($json['examples']);
        if (!$wrapped && $json !== [] && !array_is_list($json)) {
            return $fail('facit-filen har fel struktur');
        }
        if (!$wrapped && $json === []) {
            $json = ['company' => $company, 'examples' => []];
            $wrapped = true;
        }
        $rows = $wrapped ? $json['examples'] : $json;

        $written = 1;
        $found = false;
        foreach ($rows as $i => $old) {
            if (!is_array($old) || !isset($old['id']) || !is_scalar($old['id']) || mb_substr(trim((string) $old['id']), 0, 80) !== $row['id']) {
                continue;
            }
            $found = true;
            if (!empty($old['held_out'])) {
                $written = 0;
                break;
            }
            $rows[$i]['type'] = $row['type'];
            $rows[$i]['label'] = $row['label'];
            $rows[$i]['subject'] = $row['subject'];
            $rows[$i]['snippet'] = $row['snippet'];
            $rows[$i]['held_out'] = false;
            break;
        }
        if (!$found) {
            $rows[] = $row;
        }
        $res = [
            'ok' => true,
            'sent' => 0,
            'would_send' => false,
            'written' => $written,
            'company' => $company,
            'id_hash' => substr(hash('sha256', (string) $row['id']), 0, 12),
        ];
        if ($written === 0) {
            $res['skipped'] = 'held_out';

            return $res;
        }
        if ($wrapped) {
            $json['examples'] = array_values($rows);
        } else {
            $json = array_values($rows);
        }
        $out = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($out)) {
            return $fail('kunde inte skriva facit-filen');
        }
        rewind($fh);
        if (!ftruncate($fh, 0) || fwrite($fh, $out) !== strlen($out)) {
            return $fail('kunde inte skriva facit-filen');
        }
        fflush($fh);

        return $res;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Regel-etikett för precheck: siffror till '#', e-post till '[mejl]', max 80 tecken.
 * Inga andra delar av texten får följa med. reason från precheck måste vara fasta etiketter, aldrig matchad meddelandetext.
 */
function flow_inkorg_facit_rule_label(string $reason): string
{
    $label = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '[mejl]', $reason) ?? $reason;
    $label = preg_replace('/\d/u', '#', $label) ?? $label;

    return mb_substr(trim($label), 0, 80);
}

/**
 * Dry-klassning av en facit-rad med källa och regel-etikett. Skriver inget.
 * Använder samma precheck och Grok som inkorgen.
 *
 * @param array<string, mixed> $row
 * @return array{pred: string, source: string, rule: string}
 */
function flow_inkorg_facit_predict_detail(array $row): array
{
    $company = flow_inkorg_facit_company_id((string) ($row['company'] ?? '')) ?: (flow_inkorg_facit_companies()[0] ?? '');
    // Facit lagrar alltid u@example.com. Den adressen räknas som egen avsändare
    // och hoppar då över engelsk-regeln, så prediktionen använder en påhittad extern avsändare.
    $msg = [
        'from' => 'kontakt@fragaren.example.se',
        'from_name' => '',
        'subject' => (string) ($row['subject'] ?? ''),
        'body' => (string) ($row['snippet'] ?? ''),
        'body_text' => (string) ($row['snippet'] ?? ''),
        'company' => $company,
        'source' => 'graph-' . $company,
        'graph_mailbox' => $company,
        'to' => 'info@' . $company . '.example.test',
        'test' => true,
    ];
    if (function_exists('flow_inkorg_spam_precheck')) {
        $spam = flow_inkorg_spam_precheck($msg);
        if (is_array($spam)) {
            $type = (string) ($spam['type'] ?? '');
            if (function_exists('flow_inkorg_type_new')) {
                $type = flow_inkorg_type_new($type);
            }

            return [
                'pred' => $type,
                'source' => 'precheck',
                'rule' => flow_inkorg_facit_rule_label((string) ($spam['reason'] ?? '')),
            ];
        }
    }
    if (function_exists('flow_inkorg_own_webform_lead')) {
        $own = flow_inkorg_own_webform_lead($msg);
        if (is_array($own)) {
            return [
                'pred' => function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) $own['type']) : (string) $own['type'],
                'source' => 'rule',
                'rule' => 'Eget webbformulär',
            ];
        }
    }
    if (function_exists('flow_inkorg_llm_classify')) {
        try {
            $pred = flow_inkorg_llm_classify($msg);
        } catch (Throwable) {
            $pred = null;
        }
        if (is_array($pred)) {
            $type = (string) ($pred['type'] ?? '');
            if (function_exists('flow_inkorg_type_new')) {
                $type = flow_inkorg_type_new($type);
            }

            return ['pred' => $type, 'source' => 'grok', 'rule' => ''];
        }
    }

    return ['pred' => '', 'source' => 'error', 'rule' => ''];
}

/** Bara typen, för anropare som inte behöver källa eller regel. */
function flow_inkorg_facit_predict(array $row): string
{
    return flow_inkorg_facit_predict_detail($row)['pred'];
}
