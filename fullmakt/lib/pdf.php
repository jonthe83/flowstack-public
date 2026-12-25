<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);

require_once FULLMAKT_ROOT . '/vendor/fpdf/fpdf.php';
require_once __DIR__ . '/document.php';

final class FullmaktPdf extends FPDF
{
    private array $doc;
    private string $anlaggningsId;
    private string $datumOrt;
    private string $signaturePng;

    public function __construct(array $doc, string $anlaggningsId, string $datumOrt, string $signaturePng)
    {
        parent::__construct('P', 'mm', 'A4');
        $this->doc = $doc;
        $this->anlaggningsId = $anlaggningsId;
        $this->datumOrt = $datumOrt;
        $this->signaturePng = $signaturePng;
        $this->SetAutoPageBreak(false);
        $this->SetMargins(14, 10, 14);
        $this->SetCompression(true);
    }

    public function render(): string
    {
        $this->AddPage();
        $this->drawDocument();
        return $this->Output('S');
    }

    private function t(string $s): string
    {
        $out = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $s);
        return $out === false ? $s : $out;
    }

    private function drawDocument(): void
    {
        $d = fullmakt_ellevio_document($this->doc, $this->anlaggningsId, $this->datumOrt, false);
        $plant = $d['sections'][0];
        $installer = $d['sections'][1]['fields'];
        $holder = $d['sections'][2]['fields'];
        $x = 14.0;
        $w = 182.0;
        $y = 22.0;
        $this->SetFont('Helvetica', 'B', 13);
        $this->SetXY($x, $y);
        $this->Cell($w, 6, $this->t($d['title']));

        $y = 29.0;
        $this->SetFont('Helvetica', '', 8.2);
        $this->SetXY($x, $y);
        $this->MultiCell($w, 3.7, $this->t($d['intro']));

        $y = 38.5;
        $this->SetFont('Helvetica', '', 9);
        $this->checkbox($x, $y, $d['types'][0]['label'], $d['types'][0]['on']);
        $this->checkbox($x + 42, $y, $d['types'][1]['label'], $d['types'][1]['on']);
        $this->checkbox($x + 86, $y, $d['types'][2]['label'], $d['types'][2]['on']);

        $y = 46.5;
        $this->sectionBar($x, $y, $w, $plant['title']);
        $y = 52.0;
        $this->SetFont('Helvetica', '', 7.5);
        $this->SetXY($x, $y);
        $this->Cell($w, 3.5, $this->t((string) ($plant['note'] ?? '')));

        $y = 56.5;
        $this->SetFont('Helvetica', '', 8);
        $this->SetXY($x, $y);
        $this->Cell(32, 8, $this->t($plant['fields'][0]['label']));
        $this->drawAidBoxes($x + 34, $y, 148, $plant['fields'][0]['value']);

        $y = 67.0;
        $this->fieldBox($x, $y, $w, 11, $plant['fields'][1]['label'], $plant['fields'][1]['value']);

        $y = 79.0;
        $this->SetFont('Helvetica', '', 7.5);
        $this->SetXY($x, $y);
        $this->Cell($w, 3.5, $this->t((string) ($plant['footnote'] ?? '')));

        $y = 85.0;
        $this->sectionBar($x, $y, $w, $d['sections'][1]['title']);
        $y = 90.5;
        $left = 118.0;
        $right = 64.0;
        $row = 11.2;
        $this->fieldBox($x, $y, $left, $row, $installer[0]['label'], $installer[0]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $installer[1]['label'], $installer[1]['value']);
        $y += $row;
        $this->fieldBox($x, $y, $left, $row, $installer[2]['label'], $installer[2]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $installer[3]['label'], $installer[3]['value']);
        $y += $row;
        $this->fieldBox($x, $y, $left, $row, $installer[4]['label'], $installer[4]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $installer[5]['label'], $installer[5]['value']);
        $y += $row;
        $this->fieldBox($x, $y, 55, $row, $installer[6]['label'], $installer[6]['value']);
        $this->fieldBox($x + 55, $y, $w - 55, $row, $installer[7]['label'], $installer[7]['value']);

        $y += $row + 4.5;
        $this->sectionBar($x, $y, $w, $d['sections'][2]['title']);
        $y += 5.5;
        $this->fieldBox($x, $y, $left, $row, $holder[0]['label'], $holder[0]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $holder[1]['label'], $holder[1]['value']);
        $y += $row;
        $this->fieldBox($x, $y, $left, $row, $holder[2]['label'], $holder[2]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $holder[3]['label'], $holder[3]['value']);
        $y += $row;
        $this->fieldBox($x, $y, $left, $row, $holder[4]['label'], $holder[4]['value']);
        $this->fieldBox($x + $left, $y, $right, $row, $holder[5]['label'], $holder[5]['value']);
        $y += $row;
        $this->fieldBox($x, $y, 55, $row, $holder[6]['label'], $holder[6]['value']);
        $this->fieldBox($x + 55, $y, $w - 55, $row, $holder[7]['label'], $holder[7]['value']);

        $y += $row + 5.0;
        $this->SetFont('Helvetica', '', 8.2);
        $this->SetXY($x, $y);
        $this->MultiCell($w, 3.8, $this->t($d['legal']));

        $y = $this->GetY() + 4.0;
        $this->sectionBar($x, $y, $w, $d['sign_title']);
        $y += 5.5;
        $this->fieldBox($x, $y, $w, 12, $d['datum_label'], $d['datum']);

        $y += 12.0;
        $sigW = 112.0;
        $nameW = $w - $sigW;
        $sigH = 32.0;
        $this->Rect($x, $y, $sigW, $sigH);
        $this->SetFont('Helvetica', '', 7);
        $this->SetXY($x + 1.4, $y + 1.0);
        $this->Cell($sigW - 2.8, 3.2, $this->t($d['sign_label']));
        $this->drawSignature($x + 4, $y + 5.5, $sigW - 8, $sigH - 8);

        $this->Rect($x + $sigW, $y, $nameW, $sigH);
        $this->SetFont('Helvetica', '', 7);
        $this->SetXY($x + $sigW + 1.4, $y + 1.0);
        $this->Cell($nameW - 2.8, 3.2, $this->t($d['name_label']));
        $this->SetFont('Helvetica', '', 10);
        $this->SetXY($x + $sigW + 1.4, $y + 12);
        $this->MultiCell($nameW - 2.8, 5, $this->t($d['name']));
    }

    private function sectionBar(float $x, float $y, float $w, string $title): void
    {
        $this->SetFont('Helvetica', 'B', 9.5);
        $this->SetXY($x, $y);
        $this->Cell($w, 5, $this->t($title));
        $this->SetLineWidth(0.35);
        $this->Line($x, $y + 5.1, $x + $w, $y + 5.1);
        $this->SetLineWidth(0.22);
    }

    private function checkbox(float $x, float $y, string $label, bool $on): void
    {
        $s = 3.6;
        $this->SetLineWidth(0.25);
        $this->Rect($x, $y, $s, $s);
        if ($on) {
            $this->SetLineWidth(0.45);
            $this->Line($x + 0.6, $y + 1.9, $x + 1.45, $y + 2.85);
            $this->Line($x + 1.45, $y + 2.85, $x + 3.05, $y + 0.65);
            $this->SetLineWidth(0.25);
        }
        $this->SetXY($x + $s + 1.6, $y - 0.35);
        $this->Cell(70, $s + 0.7, $this->t($label));
    }

    private function fieldBox(float $x, float $y, float $w, float $h, string $label, string $value): void
    {
        $this->SetLineWidth(0.22);
        $this->Rect($x, $y, $w, $h);
        $this->SetFont('Helvetica', '', 6.6);
        $this->SetTextColor(60, 60, 60);
        $this->SetXY($x + 1.3, $y + 0.7);
        $this->Cell($w - 2.6, 3.0, $this->t($label));
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Helvetica', '', 9.5);
        $this->SetXY($x + 1.3, $y + 4.0);
        $this->Cell($w - 2.6, 5.5, $this->t($value));
    }

    private function drawAidBoxes(float $x, float $y, float $totalW, string $id): void
    {
        $groups = 6;
        $groupGap = 3.2;
        $boxGap = 0.7;
        $inner = $totalW - (($groups - 1) * $groupGap);
        $box = ($inner - ($groups * 2 * $boxGap)) / 18;
        $h = 8.0;
        $cursor = $x;
        $this->SetFont('Helvetica', 'B', 10);
        $this->SetLineWidth(0.28);
        for ($g = 0; $g < $groups; $g++) {
            for ($i = 0; $i < 3; $i++) {
                $idx = $g * 3 + $i;
                $this->Rect($cursor, $y, $box, $h);
                $ch = $id[$idx] ?? '';
                if ($ch !== '') {
                    $this->SetXY($cursor, $y + 1.4);
                    $this->Cell($box, 5.4, $this->t($ch), 0, 0, 'C');
                }
                $cursor += $box + $boxGap;
            }
            $cursor += $groupGap - $boxGap;
        }
    }

    private function drawSignature(float $x, float $y, float $w, float $h): void
    {
        if ($this->signaturePng === '') {
            return;
        }
        $tmp = FULLMAKT_TMP . '/sig-' . bin2hex(random_bytes(6)) . '.png';
        if (file_put_contents($tmp, $this->signaturePng) === false) {
            return;
        }
        try {
            $info = @getimagesize($tmp);
            if ($info === false || empty($info[0]) || empty($info[1])) {
                return;
            }
            $iw = (float) $info[0];
            $ih = (float) $info[1];
            $scale = min($w / $iw, $h / $ih);
            $dw = $iw * $scale;
            $dh = $ih * $scale;
            $dx = $x + ($w - $dw) / 2;
            $dy = $y + ($h - $dh) / 2;
            $this->Image($tmp, $dx, $dy, $dw, $dh, 'PNG');
        } finally {
            @unlink($tmp);
        }
    }
}

function fullmakt_decode_signature_png(string $dataUrl): ?string
{
    $dataUrl = trim($dataUrl);
    if ($dataUrl === '') {
        return null;
    }
    if (preg_match('#^data:image/png;base64,(.+)$#s', $dataUrl, $m)) {
        $bin = base64_decode($m[1], true);
    } else {
        $bin = base64_decode($dataUrl, true);
    }
    if ($bin === false || strlen($bin) < 80 || strlen($bin) > 900000) {
        return null;
    }
    if (strncmp($bin, "\x89PNG\r\n\x1a\n", 8) !== 0) {
        return null;
    }
    // En komprimerad PNG kan vara liten men ha miljontals pixlar, så filstorleken räcker inte.
    $size = @getimagesizefromstring($bin);
    if (!is_array($size) || $size[0] * $size[1] > 4000000) {
        return null;
    }
    return $bin;
}

function fullmakt_decode_b64_file(string $raw, int $maxBytes): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('#^data:[^;]+;base64,(.+)$#s', $raw, $m)) {
        $bin = base64_decode($m[1], true);
    } else {
        $bin = base64_decode($raw, true);
    }
    if ($bin === false || $bin === '') {
        return null;
    }
    if (strlen($bin) > $maxBytes) {
        return null;
    }
    return $bin;
}

function fullmakt_signature_has_ink(string $png): bool
{
    if (!function_exists('imagecreatefromstring')) {
        return strlen($png) > 200;
    }
    $im = @imagecreatefromstring($png);
    if ($im === false) {
        return false;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $ink = 0;
    $stepX = max(1, (int) floor($w / 100));
    $stepY = max(1, (int) floor($h / 60));
    for ($x = 0; $x < $w; $x += $stepX) {
        for ($y = 0; $y < $h; $y += $stepY) {
            $rgba = imagecolorat($im, $x, $y);
            $a = ($rgba & 0x7F000000) >> 24;
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            if ($a > 110) {
                continue;
            }
            if ($r < 245 || $g < 245 || $b < 245) {
                $ink++;
                if ($ink >= 10) {
                    imagedestroy($im);
                    return true;
                }
            }
        }
    }
    imagedestroy($im);
    return false;
}

function fullmakt_signature_transparent(string $png): string
{
    if (!function_exists('imagecreatefromstring')) {
        return $png;
    }
    $im = @imagecreatefromstring($png);
    if ($im === false) {
        return $png;
    }
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $w = imagesx($im);
    $h = imagesy($im);
    $clear = imagecolorallocatealpha($im, 255, 255, 255, 127);
    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $rgba = imagecolorat($im, $x, $y);
            $a = ($rgba & 0x7F000000) >> 24;
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            if ($a > 110 || ($r > 245 && $g > 245 && $b > 245)) {
                imagesetpixel($im, $x, $y, $clear);
            }
        }
    }
    ob_start();
    imagepng($im);
    imagedestroy($im);
    $out = ob_get_clean();
    return $out !== false && $out !== '' ? $out : $png;
}

function fullmakt_trim_signature_png(string $png): string
{
    if (!function_exists('imagecreatefromstring')) {
        return $png;
    }
    $im = @imagecreatefromstring($png);
    if ($im === false) {
        return $png;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $minX = $w;
    $minY = $h;
    $maxX = -1;
    $maxY = -1;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $rgba = imagecolorat($im, $x, $y);
            $a = ($rgba & 0x7F000000) >> 24;
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            if ($a > 110 || ($r > 245 && $g > 245 && $b > 245)) {
                continue;
            }
            if ($x < $minX) {
                $minX = $x;
            }
            if ($y < $minY) {
                $minY = $y;
            }
            if ($x > $maxX) {
                $maxX = $x;
            }
            if ($y > $maxY) {
                $maxY = $y;
            }
        }
    }
    if ($maxX < $minX) {
        imagedestroy($im);
        return $png;
    }
    $pad = 2;
    $minX = max(0, $minX - $pad);
    $minY = max(0, $minY - $pad);
    $maxX = min($w - 1, $maxX + $pad);
    $maxY = min($h - 1, $maxY + $pad);
    $cw = $maxX - $minX + 1;
    $ch = $maxY - $minY + 1;
    $crop = imagecreatetruecolor($cw, $ch);
    imagealphablending($crop, false);
    imagesavealpha($crop, true);
    $clear = imagecolorallocatealpha($crop, 255, 255, 255, 127);
    imagefilledrectangle($crop, 0, 0, $cw, $ch, $clear);
    imagealphablending($crop, true);
    imagecopy($crop, $im, 0, 0, $minX, $minY, $cw, $ch);
    imagedestroy($im);
    ob_start();
    imagepng($crop);
    imagedestroy($crop);
    $out = ob_get_clean();
    return $out !== false && $out !== '' ? $out : $png;
}

function fullmakt_fit_sig_box(string $png, array $box): array
{
    $iw = 70.0;
    $ih = 16.0;
    if (function_exists('imagecreatefromstring')) {
        $im = @imagecreatefromstring($png);
        if ($im !== false) {
            $iw = (float) max(1, imagesx($im));
            $ih = (float) max(1, imagesy($im));
            imagedestroy($im);
        }
    }
    $scale = min($box['w'] / $iw, $box['h'] / $ih);
    $dw = $iw * $scale;
    $dh = $ih * $scale;
    return [
        'x' => $box['x'],
        'y' => $box['y'] + $box['h'] - $dh,
        'w' => $dw,
        'h' => $dh,
    ];
}

function fullmakt_sig_box(array $doc): array
{
    $sig = $doc['sig'] ?? null;
    if (!is_array($sig)) {
        $sig = [];
    }
    return [
        'x' => (float) ($sig['x'] ?? $doc['sig_x'] ?? 28),
        'y' => (float) ($sig['y'] ?? $doc['sig_y'] ?? 198),
        'w' => (float) ($sig['w'] ?? $doc['sig_w'] ?? 70),
        'h' => (float) ($sig['h'] ?? $doc['sig_h'] ?? 16),
    ];
}

function fullmakt_write_tmp(string $bytes, string $suffix): string
{
    $path = FULLMAKT_TMP . '/ov-' . bin2hex(random_bytes(6)) . $suffix;
    if (file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Kunde inte skriva tempfil');
    }
    return $path;
}

function fullmakt_redact_log_line(string $line, string $token = '', string $path = ''): string
{
    if ($path !== '') {
        $line = str_replace($path, 'source.pdf', $line);
        $base = basename($path);
        if ($base !== '' && $base !== '.' && $base !== 'source.pdf') {
            $line = str_replace($base, 'source.pdf', $line);
        }
        $stem = pathinfo($path, PATHINFO_FILENAME);
        if (is_string($stem) && strlen($stem) >= 16) {
            $line = str_replace($stem, '[token]', $line);
        }
    }
    if ($token !== '') {
        $line = str_replace($token, '[token]', $line);
    }
    $line = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[mejl]', $line) ?? $line;
    return $line;
}

function fullmakt_try_fpdi(string $srcPdf, string $sigPng, array $box): ?string
{
    $autoload = FULLMAKT_ROOT . '/vendor/fpdi/autoload.php';
    if (!is_file($autoload)) {
        return null;
    }
    require_once FULLMAKT_ROOT . '/vendor/fpdf/fpdf.php';
    require_once $autoload;
    $tmp = fullmakt_write_tmp($sigPng, '.png');
    try {
        $pdf = new \setasign\Fpdi\Fpdi('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCompression(true);
        $pageCount = $pdf->setSourceFile($srcPdf);
        if ($pageCount < 1) {
            return null;
        }
        for ($i = 1; $i <= $pageCount; $i++) {
            $tpl = $pdf->importPage($i);
            $size = $pdf->getTemplateSize($tpl);
            $orientation = ($size['width'] > $size['height']) ? 'L' : 'P';
            $pdf->AddPage($orientation, [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl);
            if ($i === 1) {
                $pdf->Image($tmp, $box['x'], $box['y'], $box['w'], $box['h'], 'PNG');
            }
        }
        return $pdf->Output('S');
    } catch (Throwable $e) {
        $msg = strtolower($e->getMessage());
        $needs = str_contains($msg, 'compression') || str_contains($msg, 'xref') || str_contains($msg, 'cross-reference') || str_contains($msg, 'object stream');
        $norm = dirname(__DIR__, 2) . '/src/esign_pdf_normalize.php';
        if ($needs && empty($GLOBALS['_FLOW_ESIGN_FPDI_RETRY']) && is_file($norm)) {
            require_once $norm;
            $GLOBALS['_FLOW_ESIGN_FPDI_RETRY'] = true;
            try {
                $raw = (string) file_get_contents($srcPdf);
                if (function_exists('flow_esign_pdf_normalize')) {
                    $fixed = flow_esign_pdf_normalize($raw, true);
                    if (!empty($fixed['ok']) && is_string($fixed['pdf'] ?? null) && $fixed['pdf'] !== '') {
                        $tmpPdf = fullmakt_write_tmp($fixed['pdf'], '.pdf');
                        try {
                            return fullmakt_try_fpdi($tmpPdf, $sigPng, $box);
                        } finally {
                            @unlink($tmpPdf);
                        }
                    }
                }
            } finally {
                unset($GLOBALS['_FLOW_ESIGN_FPDI_RETRY']);
            }
        }
        fullmakt_log('overlay.log', 'fpdi ' . fullmakt_redact_log_line($e->getMessage(), '', $srcPdf));
        return null;
    } finally {
        @unlink($tmp);
    }
}

function fullmakt_overlay_png_fallback(string $previewPath, string $sigPng, array $box): string
{
    if (!function_exists('imagecreatefrompng') || !is_readable($previewPath)) {
        throw new RuntimeException('PNG-förhandsvisning saknas för fallback');
    }
    $page = @imagecreatefrompng($previewPath);
    if ($page === false) {
        $raw = file_get_contents($previewPath);
        $page = $raw !== false ? @imagecreatefromstring($raw) : false;
    }
    if ($page === false) {
        throw new RuntimeException('Kunde inte läsa förhandsvisning');
    }
    $sigIm = @imagecreatefromstring($sigPng);
    if ($sigIm === false) {
        imagedestroy($page);
        throw new RuntimeException('Kunde inte läsa signatur');
    }
    imagealphablending($page, true);
    imagesavealpha($page, true);
    $pw = imagesx($page);
    $ph = imagesy($page);
    $sx = (int) round($box['x'] / 210.0 * $pw);
    $sy = (int) round($box['y'] / 297.0 * $ph);
    $sw = max(1, (int) round($box['w'] / 210.0 * $pw));
    $sh = max(1, (int) round($box['h'] / 297.0 * $ph));
    imagecopyresampled($page, $sigIm, $sx, $sy, 0, 0, $sw, $sh, imagesx($sigIm), imagesy($sigIm));
    imagedestroy($sigIm);
    $tmp = FULLMAKT_TMP . '/page-' . bin2hex(random_bytes(6)) . '.png';
    imagepng($page, $tmp);
    imagedestroy($page);
    try {
        require_once FULLMAKT_ROOT . '/vendor/fpdf/fpdf.php';
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCompression(true);
        $pdf->AddPage();
        $pdf->Image($tmp, 0, 0, 210, 297, 'PNG');
        return $pdf->Output('S');
    } finally {
        @unlink($tmp);
    }
}

/**
 * @return array{0: string, 1: string} pdf bytes, method
 */
function fullmakt_build_overlay_pdf(array $doc, string $signaturePng): array
{
    $token = (string) ($doc['token'] ?? '');
    $src = fullmakt_original_pdf_path($token);
    $preview = fullmakt_preview_png_path($token);
    $box = fullmakt_sig_box($doc);
    $sig = fullmakt_trim_signature_png(fullmakt_signature_transparent($signaturePng));
    $box = fullmakt_fit_sig_box($sig, $box);

    if (is_readable($src)) {
        $fpdi = fullmakt_try_fpdi($src, $sig, $box);
        if (is_string($fpdi) && strncmp($fpdi, '%PDF', 4) === 0) {
            return [$fpdi, 'fpdi'];
        }
    }
    if (is_readable($preview)) {
        return [fullmakt_overlay_png_fallback($preview, $sig, $box), 'png'];
    }
    throw new RuntimeException('Kunde inte stämpla PDF (varken FPDI eller PNG-fallback)');
}

function fullmakt_build_ellevio_pdf(array $doc, string $signaturePng): string
{
    $now = fullmakt_now();
    $ort = trim((string) ($doc['ort'] ?? ''));
    $datumOrt = $now->format('Y-m-d') . ($ort !== '' ? ', ' . $ort : '');
    $aid = preg_replace('/\D+/', '', (string) ($doc['anlaggnings_id'] ?? '')) ?? '';
    $pdf = new FullmaktPdf($doc, $aid, $datumOrt, $signaturePng);
    return $pdf->render();
}

/**
 * Signerad PDF för alla v1-typer. Dokumentets sidor byggs först utan egen signeringssida, SHA-256 räknas på dem och
 * src/esign_evidence.php lägger till bevissidan «Signering» med förseglingen. Går beviset inte att bygga används
 * byggarens egen signeringssida som förut (ingen signering faller på beviset).
 *
 * @return array{0: string, 1: string} pdf bytes, method
 */
function fullmakt_build_pdf(array $doc, string $signaturePng): array
{
    $evidence = dirname(FULLMAKT_ROOT) . '/src/esign_evidence.php';
    if (is_file($evidence)) {
        require_once $evidence;
    }
    if (function_exists('flow_ev_seal_body') && function_exists('flow_ev_collect_v1')) {
        $tmpPng = '';
        try {
            flow_ev_body_only(true);
            try {
                [$body, $method] = fullmakt_build_pdf_inner($doc, $signaturePng);
            } finally {
                flow_ev_body_only(false);
            }
            if (strncmp($body, '%PDF-', 5) !== 0) {
                return [$body, $method];
            }
            if ($signaturePng !== '') {
                $sig = $signaturePng;
                try {
                    $sig = fullmakt_trim_signature_png(fullmakt_signature_transparent($signaturePng));
                } catch (Throwable) {
                    $sig = $signaturePng;
                }
                $tmpPng = fullmakt_write_tmp($sig, '.png');
            }
            $input = flow_ev_collect_v1($doc, $tmpPng, $method, $_POST, fullmakt_evidence_doc_info($doc));

            return [flow_ev_seal_body($body, $input), $method];
        } catch (Throwable $e) {
            fullmakt_log('error.log', 'bevissida ' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            if ($tmpPng !== '' && is_file($tmpPng)) {
                @unlink($tmpPng);
            }
        }
    }

    return fullmakt_build_pdf_inner($doc, $signaturePng);
}

/**
 * Typspecifika rader på bevissidan: mallens eller originalets hash och var namnteckningarna sitter.
 *
 * @return array{doc_lines: list<string>, note: string}
 */
function fullmakt_evidence_doc_info(array $doc): array
{
    $type = fullmakt_doc_type($doc);
    if ($type === 'branch_alp' && defined('FLOW_BRANCH_ALP_TEMPLATE') && is_file(FLOW_BRANCH_ALP_TEMPLATE)) {
        return ['doc_lines' => ['SHA-256 mall: ' . (string) hash_file('sha256', FLOW_BRANCH_ALP_TEMPLATE)], 'note' => 'Innehavarens namnteckning sitter på sida 1.'];
    }
    if ($type === 'seom') {
        $orig = fullmakt_original_pdf_path((string) ($doc['token'] ?? ''));
        $lines = is_file($orig) ? ['SHA-256 källfil: ' . (string) hash_file('sha256', $orig)] : [];

        return ['doc_lines' => $lines, 'note' => 'Signerad fil är blanketten omritad med samma fält, mall och installatörssignatur plus kundens underskrift. Installatörens och kundens underskrifter sitter på sida 1 och 2.'];
    }
    if ($type === 'foranmalan') {
        $sha = trim((string) ($doc['source_sha256'] ?? ''));

        return ['doc_lines' => $sha !== '' ? ['SHA-256 original: ' . $sha] : [], 'note' => 'Installatörens och innehavarens namnteckningar sitter på sida 3.'];
    }

    return ['doc_lines' => [], 'note' => ''];
}

/**
 * @return array{0: string, 1: string} pdf bytes, method
 */
function fullmakt_build_pdf_inner(array $doc, string $signaturePng): array
{
    if (fullmakt_doc_type($doc) === 'foranmalan') {
        $foranmalan = dirname(FULLMAKT_ROOT) . '/src/foranmalan_pdf.php';
        if (is_file($foranmalan)) {
            require_once $foranmalan;
        }
        if (!function_exists('flow_foranmalan_pdf_build_signed')) {
            throw new RuntimeException('Kunde inte stämpla PDF');
        }
        return [flow_foranmalan_pdf_build_signed($doc, $signaturePng), 'foranmalan'];
    }
    if (fullmakt_doc_type($doc) === 'branch_alp') {
        if (function_exists('flow_ext_require')) {
            flow_ext_require('branch_alp.php');
        }
        if (!function_exists('flow_branch_alp_build_signed')) {
            throw new RuntimeException('Kunde inte stämpla PDF');
        }
        return [flow_branch_alp_build_signed($doc, $signaturePng), 'branch_alp'];
    }
    if (fullmakt_doc_type($doc) === 'seom') {
        if (function_exists('flow_ext_require')) {
            flow_ext_require('seom_esign.php');
        }
        if (!function_exists('flow_seom_esign_build_signed')) {
            throw new RuntimeException('Kunde inte stämpla PDF');
        }
        return [flow_seom_esign_build_signed($doc, $signaturePng), 'seom'];
    }
    if (fullmakt_doc_type($doc) === 'overlay') {
        return fullmakt_build_overlay_pdf($doc, $signaturePng);
    }
    return [fullmakt_build_ellevio_pdf($doc, $signaturePng), 'ellevio'];
}
