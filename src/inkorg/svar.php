<?php

declare(strict_types=1);

/**
 * Inkorg, färdiga svar: delade textmallar per kund (tenant), ett dokument «inkorg_svar» i json_docs_t.
 * Tenant kommer ur flow_sql_doc_get/put (flow_tenant_param), aldrig ur POST. Inget här skickar eller sparar utkast.
 */

const FLOW_INKORG_SVAR_DOC = 'inkorg_svar';
const FLOW_INKORG_SVAR_MAX_NAME = 80;
const FLOW_INKORG_SVAR_MAX_TEXT = 5000;
const FLOW_INKORG_SVAR_MAX_ITEMS = 100;

/** @return array<int, array{id:string,name:string,text:string,updated_at:string}> */
function flow_inkorg_svar_defaults(): array
{
    $rows = [
        ['Tack för ditt mejl', "Hej {förnamn}!\n\nTack för ditt mejl. Vi har tagit emot det och återkommer så snart vi kan.\n\nVänliga hälsningar\n{avsändare}"],
        ['Vi tittar på det', "Hej {förnamn}!\n\nVi tittar på ärendet och hör av oss när vi vet mer.\n\nVänliga hälsningar\n{avsändare}"],
        ['Behöver mer information', "Hej {förnamn}!\n\nFör att komma vidare behöver vi lite mer information. Kan du berätta mer om ärendet?\n\nVänliga hälsningar\n{avsändare}"],
        ['Ärendet är klart', "Hej {förnamn}!\n\nÄrendet är nu klart. Hör av dig om du har fler frågor.\n\nVänliga hälsningar\n{avsändare}"],
        ['Offert skickas separat', "Hej {förnamn}!\n\nVi skickar en offert till {företag} separat.\n\nVänliga hälsningar\n{avsändare}"],
    ];
    $out = [];
    foreach ($rows as $i => [$name, $text]) {
        $out[] = ['id' => 'start_' . ($i + 1), 'name' => $name, 'text' => $text, 'updated_at' => ''];
    }

    return $out;
}

function flow_inkorg_svar_pdo(): ?PDO
{
    $pdo = function_exists('flow_sql_store_pdo') ? flow_sql_store_pdo() : null; // MySQL i drift
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    try {
        $store = flow_store();

        return method_exists($store, 'pdo') && $store->pdo() instanceof PDO ? $store->pdo() : null; // SQLite i tester
    } catch (Throwable) {
        return null;
    }
}

/** null = dokumentet saknas (visa startsvar); array = sparad lista (kan vara tom). */
function flow_inkorg_svar_stored(): ?array
{
    $pdo = flow_inkorg_svar_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $doc = flow_sql_doc_get($pdo, FLOW_INKORG_SVAR_DOC);
    if (!is_array($doc) || !is_array($doc['items'] ?? null)) {
        return null;
    }
    $out = [];
    foreach ($doc['items'] as $r) {
        if (is_array($r) && (string) ($r['id'] ?? '') !== '') {
            $out[] = [
                'id' => (string) $r['id'],
                'name' => (string) ($r['name'] ?? ''),
                'text' => (string) ($r['text'] ?? ''),
                'updated_at' => (string) ($r['updated_at'] ?? ''),
            ];
        }
    }

    return $out;
}

/** @return array<int, array{id:string,name:string,text:string,updated_at:string}> */
function flow_inkorg_svar_list(): array
{
    try {
        $s = flow_inkorg_svar_stored();
    } catch (Throwable) {
        $s = null; // aldrig 500 i svarsrutan
    }

    return $s ?? flow_inkorg_svar_defaults();
}

/** För save/delete: ett läsfel får aldrig bli startsvar som skrivs över kundens lista. */
function flow_inkorg_svar_for_write(): array
{
    try {
        return flow_inkorg_svar_stored() ?? flow_inkorg_svar_defaults();
    } catch (Throwable) {
        throw new InvalidArgumentException('Svaren kunde inte läsas just nu. Inget ändrades. Försök igen.');
    }
}

function flow_inkorg_svar_write(array $items): void
{
    $pdo = flow_inkorg_svar_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Svaren kunde inte sparas.');
    }
    flow_sql_doc_put($pdo, FLOW_INKORG_SVAR_DOC, ['v' => 1, 'items' => array_values($items)]);
}

/** @return array{id:string,name:string,text:string,updated_at:string} */
function flow_inkorg_svar_save(string $id, string $name, string $text): array
{
    $name = trim($name);
    $text = trim(str_replace("\r\n", "\n", $text));
    if ($name === '') {
        throw new InvalidArgumentException('Svaret behöver ett namn.');
    }
    if ($text === '') {
        throw new InvalidArgumentException('Svaret behöver en text.');
    }
    if (mb_strlen($name) > FLOW_INKORG_SVAR_MAX_NAME) {
        throw new InvalidArgumentException('Namnet är för långt (högst ' . FLOW_INKORG_SVAR_MAX_NAME . ' tecken).');
    }
    if (mb_strlen($text) > FLOW_INKORG_SVAR_MAX_TEXT) {
        throw new InvalidArgumentException('Texten är för lång (högst ' . FLOW_INKORG_SVAR_MAX_TEXT . ' tecken).');
    }
    $id = trim($id);
    $items = flow_inkorg_svar_for_write();
    $row = ['id' => $id, 'name' => $name, 'text' => $text, 'updated_at' => function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')];
    $found = false;
    foreach ($items as $i => $it) {
        if ($id !== '' && $it['id'] === $id) {
            $items[$i] = $row;
            $found = true;
        }
    }
    if (!$found) {
        if (count($items) >= FLOW_INKORG_SVAR_MAX_ITEMS) {
            throw new InvalidArgumentException('Högst ' . FLOW_INKORG_SVAR_MAX_ITEMS . ' svar. Ta bort något först.');
        }
        $row['id'] = 's_' . bin2hex(random_bytes(4));
        $items[] = $row;
    }
    flow_inkorg_svar_write($items);

    return $row;
}

function flow_inkorg_svar_delete(string $id): void
{
    $id = trim($id);
    $items = array_values(array_filter(flow_inkorg_svar_for_write(), static fn (array $it): bool => $it['id'] !== $id));
    flow_inkorg_svar_write($items); // även sista: tom lista, inte startsvar
}

/** @return array{förnamn:string,namn:string,företag:string,ansvarig:string,avsändare:string} */
function flow_inkorg_svar_vars(array $open, string $name): array
{
    $name = trim($name);
    $namn = $name !== '' && !str_contains($name, '@') ? $name : ''; // en e-postadress är inget namn
    $first = $namn !== '' ? (string) (preg_split('/\s+/u', $namn)[0] ?? '') : '';
    $co = '';
    foreach (['contact_company', 'customer_company', 'kund_foretag'] as $k) {
        if (trim((string) ($open[$k] ?? '')) !== '') {
            $co = trim((string) $open[$k]);
            break;
        }
    }
    $ansvarig = '';
    $assignee = trim((string) ($open['assignee'] ?? ''));
    if ($assignee !== '' && function_exists('flow_who_person_by_id')) {
        $ansvarig = trim((string) (flow_who_person_by_id($assignee)['name'] ?? ''));
    }

    return ['förnamn' => $first, 'namn' => $namn, 'företag' => $co, 'ansvarig' => $ansvarig, 'avsändare' => flow_inkorg_me()];
}

/** De ifyllda värdena (inga tomma), längst först: förhandsvisningen markerar dem. @return list<string> */
function flow_inkorg_svar_values(array $open, string $name): array
{
    $vals = array_values(array_filter(flow_inkorg_svar_vars($open, $name), static fn (string $v): bool => $v !== ''));
    usort($vals, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

    return $vals;
}

/** Okända {variabler} lämnas orörda. Värden expanderas inte rekursivt (ett enda pass). */
function flow_inkorg_svar_fill(string $text, array $vars): string
{
    $out = (string) preg_replace_callback('/\{(förnamn|namn|företag|ansvarig|avsändare)\}/u', static fn (array $m): string => (string) ($vars[$m[1]] ?? ''), $text);
    $out = (string) preg_replace('/(?<=\p{L}) +(?=[!,.])/u', '', $out); // «Hej !» → «Hej!»

    return $out;
}

/** Attributsäker JSON (e() av anroparen eller redan hex-kodad): id, name, raw, filled. */
function flow_inkorg_svar_json(array $open, string $name = ''): string
{
    $vars = flow_inkorg_svar_vars($open, $name);
    $rows = [];
    foreach (flow_inkorg_svar_list() as $it) {
        $rows[] = ['id' => $it['id'], 'name' => $it['name'], 'raw' => $it['text'], 'filled' => flow_inkorg_svar_fill($it['text'], $vars)];
    }

    return (string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}
