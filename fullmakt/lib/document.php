<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ellevio-fullmaktens text. Samma struktur ritas i PDF:en och visas på
 * signeringssidan. En ny blankett byts här.
 *
 * @return array{
 *   title:string,
 *   intro:string,
 *   types:list<array{key:string,label:string,on:bool}>,
 *   sections:list<array{title:string,note?:string,footnote?:string,fields:list<array{label:string,value:string}>}>,
 *   legal:string,
 *   sign_title:string,
 *   datum_label:string,
 *   datum:string,
 *   sign_label:string,
 *   name_label:string,
 *   name:string
 * }
 */
function fullmakt_ellevio_document(array $doc, string $anlaggningsId = '', string $datumOrt = '', bool $maskPnr = false): array
{
    $inst = fullmakt_installer_for($doc);
    $typ = (string) ($doc['typ'] ?? 'privatperson');
    $name = (string) ($doc['namn'] ?? '');
    $pnr = (string) ($doc['personnummer'] ?? '');
    if ($maskPnr) {
        $pnr = fullmakt_ellevio_mask_pnr($pnr);
    }
    $aid = preg_replace('/\D+/', '', $anlaggningsId) ?? '';
    if ($aid === '') {
        $aid = preg_replace('/\D+/', '', (string) ($doc['anlaggnings_id'] ?? '')) ?? '';
    }
    if ($datumOrt === '') {
        $ort = trim((string) ($doc['ort'] ?? ''));
        $when = function_exists('fullmakt_now') ? fullmakt_now() : new DateTimeImmutable('now');
        $datumOrt = $when->format('Y-m-d') . ($ort !== '' ? ', ' . $ort : '');
    }
    $types = [];
    foreach (FULLMAKT_TYPER as $key => $label) {
        $types[] = ['key' => $key, 'label' => $label, 'on' => $typ === $key];
    }

    return [
        'title' => 'Fullmakt avseende anmälan av produktionsanläggning',
        'intro' => 'Fullmakten är avsedd att användas av anläggningsinnehavare som är',
        'types' => $types,
        'sections' => [
            [
                'title' => 'Anläggningsinformation – Anläggnings-id på befintlig elanläggning*',
                'note' => '(finns ingen befintlig elanläggning lämna Anläggnings-id tomt)',
                'fields' => [
                    ['label' => 'Anläggnings-id', 'value' => $aid],
                    ['label' => 'Anläggningsadress', 'value' => (string) ($doc['anlaggningsadress'] ?? '')],
                ],
                'footnote' => '*Anläggnings-id hittar du vid elmätaren och på elfakturan.',
            ],
            [
                'title' => 'Fullmaktshavare Installatör',
                'fields' => [
                    ['label' => 'Installationsföretag', 'value' => (string) $inst['foretag']],
                    ['label' => 'Organisationsnummer', 'value' => (string) $inst['orgnr']],
                    ['label' => 'För- och efternamn/Installatör', 'value' => (string) $inst['namn']],
                    ['label' => 'Telefonnummer', 'value' => (string) $inst['telefon']],
                    ['label' => 'Adress', 'value' => (string) $inst['adress']],
                    ['label' => 'E-postadress', 'value' => (string) $inst['epost']],
                    ['label' => 'Postnummer', 'value' => (string) $inst['postnummer']],
                    ['label' => 'Ort', 'value' => (string) $inst['ort']],
                ],
            ],
            [
                'title' => 'Fullmaktsgivare Anläggningsinnehavare',
                'fields' => [
                    ['label' => 'För- och efternamn/Firmatecknare', 'value' => $name],
                    ['label' => 'Person-/organisationsnummer', 'value' => $pnr],
                    ['label' => 'Företagsnamn:', 'value' => (string) ($doc['foretagsnamn'] ?? '')],
                    ['label' => 'Telefonnummer', 'value' => (string) ($doc['telefon'] ?? '')],
                    ['label' => 'Folkbokförings-/sätesadress', 'value' => (string) ($doc['adress'] ?? '')],
                    ['label' => 'E-postadress', 'value' => (string) ($doc['epost'] ?? '')],
                    ['label' => 'Postnummer', 'value' => (string) ($doc['postnummer'] ?? '')],
                    ['label' => 'Ort', 'value' => (string) ($doc['ort'] ?? '')],
                ],
            ],
        ],
        'legal' => 'Jag har gett fullmaktshavaren i uppdrag att svara för anläggningens regelefterlevnad och installation.',
        'sign_title' => 'Fullmaktsgivarens underskrift',
        'datum_label' => 'Datum och ort',
        'datum' => $datumOrt,
        'sign_label' => 'Underskrift',
        'name_label' => 'Namnförtydligande',
        'name' => $name,
    ];
}

function fullmakt_ellevio_mask_pnr(string $pnr): string
{
    if (function_exists('flow_ellevio_fullmakt_mask_pnr')) {
        return flow_ellevio_fullmakt_mask_pnr($pnr);
    }
    $pnr = trim($pnr);
    if ($pnr === '') {
        return '';
    }
    $chars = preg_split('//u', $pnr, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars) || $chars === []) {
        return '';
    }
    $hidden = 0;
    for ($i = count($chars) - 1; $i >= 0 && $hidden < 4; $i--) {
        if (preg_match('/\d/u', $chars[$i]) === 1) {
            $chars[$i] = '*';
            $hidden++;
        }
    }

    return implode('', $chars);
}

/**
 * Löptexten som PDF och signeringssida delar. Tomma värden hoppas inte över,
 * så etiketten finns kvar även när fältet är tomt.
 */
function fullmakt_ellevio_document_plain(array $doc, string $anlaggningsId = '', string $datumOrt = '', bool $maskPnr = false): string
{
    $d = fullmakt_ellevio_document($doc, $anlaggningsId, $datumOrt, $maskPnr);
    $parts = [$d['title'], $d['intro']];
    foreach ($d['types'] as $type) {
        $parts[] = $type['label'];
    }
    foreach ($d['sections'] as $section) {
        $parts[] = $section['title'];
        if (isset($section['note']) && $section['note'] !== '') {
            $parts[] = $section['note'];
        }
        foreach ($section['fields'] as $field) {
            $parts[] = $field['label'];
            if ($field['value'] !== '') {
                $parts[] = $field['value'];
            }
        }
        if (isset($section['footnote']) && $section['footnote'] !== '') {
            $parts[] = $section['footnote'];
        }
    }
    $parts[] = $d['legal'];
    $parts[] = $d['sign_title'];
    $parts[] = $d['datum_label'];
    if ($d['datum'] !== '') {
        $parts[] = $d['datum'];
    }
    $parts[] = $d['sign_label'];
    $parts[] = $d['name_label'];
    if ($d['name'] !== '') {
        $parts[] = $d['name'];
    }

    return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
}

function fullmakt_ellevio_document_html(array $doc, string $anlaggningsId = ''): string
{
    $d = fullmakt_ellevio_document($doc, $anlaggningsId, '', true);
    ob_start();
    ?>
<section class="card fullmakt-doc" id="fullmakt-dokument" aria-label="Fullmakt att signera">
    <h2>Dokumentet du signerar</h2>
    <h3 class="doc-title"><?= e($d['title']) ?></h3>
    <p class="doc-prose"><?= e($d['intro']) ?></p>
    <div class="typer" role="group" aria-label="Typ av innehavare">
        <?php foreach ($d['types'] as $type): ?>
            <span class="typ<?= $type['on'] ? ' is-on' : '' ?>">
                <span class="box" aria-hidden="true"><?= $type['on'] ? '✓' : '' ?></span>
                <?= e($type['label']) ?>
            </span>
        <?php endforeach; ?>
    </div>
    <?php foreach ($d['sections'] as $section): ?>
        <h3 class="doc-section"><?= e($section['title']) ?></h3>
        <?php if (!empty($section['note'])): ?>
            <p class="doc-note"><?= e($section['note']) ?></p>
        <?php endif; ?>
        <dl class="doc-grid">
            <?php foreach ($section['fields'] as $field): ?>
                <div class="kv">
                    <dt><?= e($field['label']) ?></dt>
                    <dd><?= $field['value'] === '' ? '—' : e($field['value']) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <?php if (!empty($section['footnote'])): ?>
            <p class="doc-note"><?= e($section['footnote']) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="doc-prose"><?= e($d['legal']) ?></p>
    <h3 class="doc-section"><?= e($d['sign_title']) ?></h3>
    <dl class="doc-grid">
        <div class="kv">
            <dt><?= e($d['datum_label']) ?></dt>
            <dd><?= $d['datum'] === '' ? '—' : e($d['datum']) ?></dd>
        </div>
        <div class="kv">
            <dt><?= e($d['name_label']) ?></dt>
            <dd><?= $d['name'] === '' ? '—' : e($d['name']) ?></dd>
        </div>
    </dl>
    <p class="doc-note"><?= e($d['sign_label']) ?> görs med knappen nedan.</p>
</section>
    <?php
    return (string) ob_get_clean();
}

/**
 * Läser vilken fullmaktshavaradress ett dokument visar. Skriver inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function fullmakt_installer_address_dispatch(array $input): array
{
    $fail = static function (string $error, int $status): array {
        return [
            'ok' => false,
            'error' => $error,
            'action' => 'fullmakt.installer_address',
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
            'status' => $status,
        ];
    };
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return $fail('Fel token.', 401);
    }
    if (!function_exists('fullmakt_load_doc')) {
        return $fail('Fullmaktmodulen saknas.', 500);
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($input['token'] ?? '')) ?? '';
    if ($token === '') {
        return $fail('Ange token.', 400);
    }
    $doc = fullmakt_load_doc($token);
    if (!is_array($doc) || fullmakt_doc_type($doc) === 'overlay') {
        return $fail('Dokumentet saknas.', 404);
    }
    $inst = fullmakt_installer_for($doc);

    return [
        'ok' => true,
        'action' => 'fullmakt.installer_address',
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'kalla' => fullmakt_installer_source($doc),
        'adress' => (string) $inst['adress'],
        'postnummer' => (string) $inst['postnummer'],
        'ort' => (string) $inst['ort'],
        'created_at' => trim((string) ($doc['created_at'] ?? '')),
        'status' => 200,
    ];
}
