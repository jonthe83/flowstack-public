<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/ContactRepository.php';
require_once dirname(__DIR__) . '/kontakter/AktivitetSql.php';
require_once dirname(__DIR__) . '/kontakt_modules.php'; // flow_kontakt_module_date

/**
 * Daterade anteckningar på kontaktkortet. Läggs bara till: ingen ändring, ingen radering.
 * Tenant ur servern (flow_tenant_param), aldrig ur indata. Författaren sparas som text.
 */
const FLOW_KONTAKT_NOTE_MAX = 4000;

/** Lägger en anteckning på kontakten och returnerar radens id. Okänd kontakt (eller annan tenants) ger InvalidArgumentException och inget skrivs. */
function flow_kontakt_note_add(PDO $pdo, string $contactId, string $body, string $authorName, string $authorEmail): int
{
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        throw new InvalidArgumentException('Skriv en anteckning.');
    }
    if (mb_strlen($body) > FLOW_KONTAKT_NOTE_MAX) {
        throw new InvalidArgumentException('Anteckningen är för lång (högst 4000 tecken).');
    }
    $contactId = trim($contactId);
    $found = $contactId === '' ? [] : flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], 'id = ?', [$contactId]);
    $row = $found === [] ? null : json_decode((string) ($found[0]['row_json'] ?? ''), true);
    if ($found === [] || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed(is_array($row) ? ($row['company'] ?? null) : null))) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    try {
        if (flow_schema_ddl_allowed()) {
            flow_ensure_contact_notes_table($pdo, $driver);
        }
        $pdo->prepare('INSERT INTO contact_notes (tenant_id, contact_id, author_name, author_email, body, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([flow_tenant_param(), $contactId, mb_substr(trim($authorName), 0, 191), mb_substr(trim($authorEmail), 0, 191), $body, date('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        error_log('contact_notes: ' . substr($e->getMessage(), 0, 200));
        // InvalidArgumentException: bara den visar texten (422) i flow_public_error_text.
        throw new InvalidArgumentException('Kunde inte spara anteckningen.');
    }

    return (int) $pdo->lastInsertId();
}

/** Nyast överst. Saknad tabell eller databasfel ger tom lista, aldrig fel på kortet. @return list<array<string, mixed>> */
function flow_kontakt_notes_list(PDO $pdo, string $contactId): array
{
    try {
        $st = $pdo->prepare('SELECT id, author_name, body, created_at FROM contact_notes WHERE tenant_id = ? AND contact_id = ? ORDER BY created_at DESC, id DESC');
        $st->execute([flow_tenant_param(), $contactId]);

        return array_values($st->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException) {
        return [];
    }
}

/**
 * Senaste anteckning per kontakt («Senast i kontakt»), en fråga för alla id. Saknad tabell eller fel ger tomt.
 *
 * @param list<string> $ids
 * @return array<string,string> kontakt-id => created_at
 */
function flow_kontakt_notes_last(PDO $pdo, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    try {
        $st = $pdo->prepare('SELECT contact_id, MAX(created_at) AS last_at FROM contact_notes WHERE tenant_id = ? AND contact_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY contact_id');
        $st->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (string) $r['last_at'];
        }

        return $out;
    } catch (PDOException) {
        return [];
    }
}

/**
 * Underfråga: kontakter med en anteckning från och med $from (Y-m-d H:i:s). Okorrelerad, eget tenant-villkor, aldrig NULL-id.
 * Saknad tabell (skapas första gången någon skriver en anteckning) ger tomt fragment.
 *
 * @return array{sql:string,args:list<mixed>}
 */
function flow_kontakt_notes_recent_sql(PDO $pdo, string $from): array
{
    try {
        $pdo->prepare('SELECT 1 FROM contact_notes WHERE tenant_id = ? LIMIT 1')->execute([flow_tenant_param()]);
    } catch (PDOException) {
        return ['sql' => '', 'args' => []];
    }

    return [
        'sql' => 'SELECT ' . FlowKontaktAktivitetSql::contactIdExpr($pdo) . " FROM contact_notes WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND created_at >= ?",
        'args' => [flow_tenant_param(), $from],
    ];
}

/**
 * Tidslinjen: kontaktens anteckningar, nyast först, högst $limit (1..50). Texten kortas till 300 tecken redan i frågan.
 *
 * @param array{at:string,id:?string,incl:bool}|null $cursor
 * @return list<array<string,mixed>> id, ev_at, author_name, body
 */
function flow_kontakt_notes_timeline(PDO $pdo, string $contactId, ?array $cursor, int $limit): array
{
    $cur = FlowKontaktAktivitetSql::cursorWhere('created_at', 'id', $cursor, true);
    try {
        $st = $pdo->prepare(
            'SELECT id, created_at AS ev_at, author_name, SUBSTR(body, 1, 300) AS body FROM contact_notes WHERE tenant_id = ? AND contact_id = ?'
            . $cur['sql'] . ' ORDER BY created_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit)))
        );
        $st->execute(array_merge([flow_tenant_param(), $contactId], $cur['args']));

        return array_values($st->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException) {
        return [];
    }
}

/** Rutan «Anteckningar» under Spara-formuläret. Text escapas före nl2br. $post är formulärets action-url. */
function flow_kontakt_notes_html(string $cid, string $post): string
{
    $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    $rows = $pdo instanceof PDO ? flow_kontakt_notes_list($pdo, $cid) : [];
    $h = '<article class="card kt-notes" aria-label="Anteckningar">'
        . '<h3 class="crm-section-title">Anteckningar <span class="muted">' . count($rows) . '</span></h3>'
        . '<div class="kt-card">'
        . '<form class="kt-notes-compose" method="post" action="' . e($post) . '">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="kontakter.anteckning">'
        . '<input type="hidden" name="id" value="' . e($cid) . '">'
        . '<textarea name="body" rows="2" maxlength="' . FLOW_KONTAKT_NOTE_MAX . '" required placeholder="Skriv en anteckning…" aria-label="Ny anteckning"></textarea>'
        . '<div class="kt-notes-f"><span class="muted">Sparas med dagens datum och ditt namn.</span><button type="submit" class="btn">Lägg till</button></div>'
        . '</form>';
    if ($rows !== []) {
        $h .= '<ol class="kt-notes-tl">';
        foreach ($rows as $r) {
            $h .= '<li class="kt-notes-item"><span class="kt-notes-dot" aria-hidden="true"></span>'
                . '<div class="kt-notes-meta"><time>' . e(flow_kontakt_module_date((string) $r['created_at'])) . '</time>'
                . '<span class="kt-notes-who">' . e((string) $r['author_name']) . '</span></div>'
                . '<p class="kt-notes-text">' . nl2br(e((string) $r['body']), false) . '</p></li>';
        }
        $h .= '</ol>';
    }

    return $h . '</div></article>';
}
