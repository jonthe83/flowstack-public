<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Demodokumentet för e-signeringen (docs/DEMO.md, Återställ demodata). Ett gemensamt dokument för alla 30 exempel:
 * «Löfte om nyårsfirande» med roboten Flowy (assets/demo/flowy-pdf.png) och en fiktiv signatur för signerade.
 *
 * PDF:en byggs i PHP med appens egen FPDF vid seed, utan komprimering så att texten går att läsa i bytes.
 * Filerna skrivs på modulens egna platser (fullmakt_original_pdf_path, fullmakt_signed_pdf_path) och tas bort i
 * flow_demo_data_clear, bara för tokens från demo-tenantens egna fullmakt_docs-rader. Inget nätverk, inget utskick.
 */

const FLOW_DEMO_PDF_TITLE = 'Löfte om nyårsfirande';
const FLOW_DEMO_PDF_BODY = 'Härmed intygar jag på heder och samvete att jag på kommande nyårsafton kommer att fuldansa mellan klockan 22 och 23 med skorna i händerna.';
/** Fiktivt namn för den falska signaturen. Ingen riktig person. */
const FLOW_DEMO_PDF_SIGNER = 'Kalle Anka';

/** Samma form som tokens i fullmakt_docs (bin2hex(random_bytes(16)) och liknande). Allt annat rörs inte. */
const FLOW_DEMO_PDF_TOKEN_RE = '/\A[A-Za-z0-9_-]{16,80}\z/';

/** Laddar modulens PDF-bibliotek och lagerfunktioner. Används bara vid seed, aldrig vid sidvisning. */
function flow_demo_data_pdf_boot(): void
{
    require_once __DIR__ . '/esign.php';
    require_once __DIR__ . '/esign_pdf_normalize.php';
    flow_esign_boot_store();
}

/** Latin-1 för FPDF:s inbyggda typsnitt. Tecken utanför latin-1 blir «?». */
function flow_demo_data_pdf_text(string $text): string
{
    $out = iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $text);

    return is_string($out) ? $out : $text;
}

/**
 * Bygger en A4-sida. $signed = true lägger den fiktiva signaturen och datumet. Returnerar PDF-bytes.
 */
function flow_demo_data_pdf_build(bool $signed, string $datum): string
{
    require_once dirname(__DIR__) . '/fullmakt/vendor/fpdf/fpdf.php';
    $image = dirname(__DIR__) . '/assets/demo/flowy-pdf.png';
    if (!is_file($image)) {
        throw new RuntimeException('Demobilden saknas');
    }
    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetCompression(false);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTitle(flow_demo_data_pdf_text(FLOW_DEMO_PDF_TITLE));
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', 'B', 20);
    $pdf->SetXY(20, 16);
    $pdf->Cell(170, 10, flow_demo_data_pdf_text(FLOW_DEMO_PDF_TITLE), 0, 1, 'C');
    $pdf->Image($image, 65, 32, 80, 80, 'PNG');
    $pdf->SetFont('Helvetica', '', 14);
    $pdf->SetXY(25, 125);
    $pdf->MultiCell(160, 8, flow_demo_data_pdf_text(FLOW_DEMO_PDF_BODY), 0, 'L');
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->SetXY(25, 184);
    $pdf->Cell(35, 8, flow_demo_data_pdf_text('Datum:'), 0, 0);
    $pdf->Line(60, 192, 120, 192);
    $pdf->SetXY(25, 206);
    $pdf->Cell(35, 8, flow_demo_data_pdf_text('Namnteckning:'), 0, 0);
    $pdf->Line(60, 220, 150, 220);
    if ($signed) {
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->SetXY(60, 184);
        $pdf->Cell(60, 8, flow_demo_data_pdf_text($datum), 0, 0);
        // Typsnitt som finns i FPDF: Times Bold Italic är närmast handskrift. Inget handskriftstypsnitt finns i repot.
        $pdf->SetFont('Times', 'BI', 26);
        $pdf->SetXY(62, 208);
        $pdf->Cell(80, 11, flow_demo_data_pdf_text(FLOW_DEMO_PDF_SIGNER), 0, 0);
    }
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->SetXY(20, 278);
    $pdf->Cell(170, 5, flow_demo_data_pdf_text('Demodokument. Allt innehåll är fiktivt.'), 0, 0, 'C');

    $out = $pdf->Output('S');
    if (!is_string($out) || strncmp($out, '%PDF-', 5) !== 0) {
        throw new RuntimeException('Demodokumentet kunde inte byggas');
    }

    return $out;
}

/**
 * Original (normaliserat som en riktig uppladdning) och signerat exemplar, med sha-värden som matchar bytes.
 * Byggs en gång per seed och delas av alla 30 dokument.
 *
 * @return array{orig: string, signed: string, upload_sha: string, normalized_sha: string, signed_sha: string}
 */
function flow_demo_data_pdf_set(string $datum): array
{
    flow_demo_data_pdf_boot();
    $raw = flow_demo_data_pdf_build(false, $datum);
    $norm = flow_esign_pdf_normalize($raw);
    if (empty($norm['ok']) || !is_string($norm['pdf'] ?? null) || $norm['pdf'] === '') {
        throw new RuntimeException('Demodokumentet gick inte att normalisera');
    }
    $signed = flow_demo_data_pdf_build(true, $datum);

    return [
        'orig' => (string) $norm['pdf'],
        'signed' => $signed,
        'upload_sha' => hash('sha256', $raw),
        'normalized_sha' => hash('sha256', (string) $norm['pdf']),
        'signed_sha' => hash('sha256', $signed),
    ];
}

/**
 * Skriver original- eller signerad PDF på modulens plats för token. Rättigheter 0640 som vid en riktig uppladdning.
 */
function flow_demo_data_pdf_write(string $token, string $bytes, bool $signed): void
{
    if (preg_match(FLOW_DEMO_PDF_TOKEN_RE, $token) !== 1) {
        throw new RuntimeException('Ogiltig token för demodokument');
    }
    $path = $signed ? fullmakt_signed_pdf_path($token) : fullmakt_original_pdf_path($token);
    if (file_put_contents($path, $bytes, LOCK_EX) === false) {
        throw new RuntimeException('Kunde inte spara demodokument');
    }
    @chmod($path, 0640);
    flow_demo_data_pdf_written($token);
}

/**
 * Tokens som skrivits av seed i den här körningen. Anrop utan argument tömmer listan och returnerar den. Används för
 * att ta bort filerna om transaktionen rullas tillbaka, så att inga föräldralösa demofiler blir kvar.
 *
 * @return list<string>
 */
function flow_demo_data_pdf_written(?string $token = null): array
{
    static $list = [];
    if ($token === null) {
        $out = $list;
        $list = [];

        return $out;
    }
    $list[] = $token;

    return $list;
}

/**
 * Tar bort demo-filerna för de givna tokens: originals/<token>.pdf|png och signed/<token>.pdf|json, i modulens
 * katalog och i de äldre signed-katalogerna. Varje token valideras mot FLOW_DEMO_PDF_TOKEN_RE. Inga mönster över
 * kataloger. Returnerar antal borttagna filer.
 *
 * Misslyckade borttagningar räknas i $fel och loggas med de första tecknen av token, aldrig hela.
 *
 * @param list<string> $tokens Tokens från demo-tenantens egna fullmakt_docs-rader, lästa före radernas borttagning.
 */
function flow_demo_data_pdf_remove(array $tokens, int &$fel = 0): int
{
    $fel = 0;
    if (!defined('FULLMAKT_DATA')) {
        return 0;
    }
    $data = rtrim((string) FULLMAKT_DATA, '/');
    $originals = [$data . '/originals' => ['.pdf', '.png']];
    $signed = [$data . '/signed' => ['.pdf', '.json']];
    if (function_exists('flow_fullmakt_signed_dirs')) {
        foreach (flow_fullmakt_signed_dirs() as $dir) {
            $signed[rtrim((string) $dir, '/')] = ['.pdf', '.json'];
        }
    }
    $removed = 0;
    foreach (array_unique($tokens) as $token) {
        if (!is_string($token) || preg_match(FLOW_DEMO_PDF_TOKEN_RE, $token) !== 1) {
            continue;
        }
        foreach ([$originals, $signed] as $dirs) {
            foreach ($dirs as $dir => $exts) {
                foreach ($exts as $ext) {
                    $file = $dir . '/' . $token . $ext;
                    if (!file_exists($file)) {
                        continue;
                    }
                    if (flow_demo_data_unlink($file)) {
                        $removed++;
                    } else {
                        $fel++;
                        error_log('demo_data: kunde inte ta bort demofil, token ' . substr($token, 0, 6) . '... (' . $ext . ')');
                    }
                }
            }
        }
    }

    return $removed;
}

/**
 * unlink som returnerar false i stället för att varna. En katalog på filens plats ger false (räknas som fel av anroparen).
 */
function flow_demo_data_unlink(string $file): bool
{
    set_error_handler(static fn(): bool => true);
    try {
        return unlink($file);
    } finally {
        restore_error_handler();
    }
}
