<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skriver om PDF 1.5+ (xref-ström, objektström, /Prev, hybrid /XRefStm)
 * till en klassisk xref som FPDI:s fria parser kan läsa.
 * qpdf eller Ghostscript används om de finns. Annars ren PHP.
 */

class FlowEsignPdfException extends RuntimeException
{
}

function flow_esign_pdf_reject_text(): string
{
    return 'PDF:en går inte att signera (krypterad eller trasig). Spara om den som PDF/A eller PDF 1.4 och försök igen.';
}

/**
 * @return array{ok:bool,pdf:string,error:string,pages:int,changed:bool,encrypted:bool}
 */
function flow_esign_pdf_normalize(string $bytes, bool $forcePhp = false): array
{
    $fail = static function (bool $encrypted = false): array {
        return [
            'ok' => false,
            'pdf' => '',
            'error' => flow_esign_pdf_reject_text(),
            'pages' => 0,
            'changed' => false,
            'encrypted' => $encrypted,
        ];
    };
    if ($bytes === '' || strncmp($bytes, '%PDF-', 5) !== 0) {
        return $fail(false);
    }
    if (!$forcePhp) {
        $external = flow_esign_pdf_external($bytes);
        if (is_string($external) && strncmp($external, '%PDF-', 5) === 0 && flow_esign_pdf_classic_xref($external)) {
            return [
                'ok' => true,
                'pdf' => $external,
                'error' => '',
                'pages' => flow_esign_pdf_count_pages($external),
                'changed' => $external !== $bytes,
                'encrypted' => false,
            ];
        }
    }
    try {
        $norm = new FlowEsignPdfNormalizer($bytes);
        $result = $norm->run();
    } catch (FlowEsignPdfException $e) {
        return $fail($e->getCode() === 415);
    } catch (Throwable) {
        return $fail(false);
    }
    if (!$result['ok']) {
        return $fail($result['encrypted']);
    }

    return $result;
}

function flow_esign_pdf_classic_xref(string $bytes): bool
{
    $pos = strrpos($bytes, 'startxref');
    if ($pos === false) {
        return false;
    }
    $tail = substr($bytes, $pos + 9, 40);
    if (!preg_match('/\s*(\d+)/', $tail, $m)) {
        return false;
    }
    $at = (int) $m[1];
    if ($at < 0 || $at >= strlen($bytes)) {
        return false;
    }
    $slice = ltrim(substr($bytes, $at, 16));

    return strncmp($slice, 'xref', 4) === 0;
}

function flow_esign_pdf_count_pages(string $bytes): int
{
    $n = preg_match_all('#/Type\s*/Page(?!s)#', $bytes);

    return is_int($n) && $n > 0 ? $n : 0;
}

function flow_esign_pdf_external(string $bytes): ?string
{
    $qpdf = flow_esign_pdf_which('qpdf');
    $gs = flow_esign_pdf_which('gs');
    if ($qpdf === '' && $gs === '') {
        return null;
    }
    $dir = sys_get_temp_dir() . '/flow-esign-pdf-' . bin2hex(random_bytes(4));
    if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return null;
    }
    $in = $dir . '/in.pdf';
    $out = $dir . '/out.pdf';
    $written = file_put_contents($in, $bytes);
    if ($written === false) {
        return null;
    }
    $ok = false;
    if ($qpdf !== '') {
        $ok = flow_esign_pdf_exec([$qpdf, '--object-streams=disable', '--stream-data=preserve', '--force-version=1.4', $in, $out]) && is_file($out);
    }
    if (!$ok && $gs !== '') {
        @unlink($out);
        $ok = flow_esign_pdf_exec([
            $gs, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.4', '-sOutputFile=' . $out, $in,
        ]) && is_file($out);
    }
    $pdf = $ok ? file_get_contents($out) : false;
    @unlink($in);
    @unlink($out);
    @rmdir($dir);
    if (!is_string($pdf) || strncmp($pdf, '%PDF-', 5) !== 0) {
        return null;
    }

    return $pdf;
}

function flow_esign_pdf_which(string $bin): string
{
    $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
    if ($path === '' || !is_executable($path)) {
        return '';
    }

    return $path;
}

/**
 * @param list<string> $cmd
 */
function flow_esign_pdf_exec(array $cmd): bool
{
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($proc) === 0;
}

final class FlowEsignPdfNormalizer
{
    private string $b;

    private int $n;

    private int $i = 0;

    /** @var array<int, array{0:string,1:int,2:int}> */
    private array $map = [];

    /** @var array<int, string> */
    private array $objStmCache = [];

    public function __construct(string $bytes)
    {
        $this->b = $bytes;
        $this->n = strlen($bytes);
    }

    /** Predictor 1, 2 (TIFF) and 10-15 (PNG, including Paeth). Used by tests. */
    public function filterForTest(string $data, int $predictor, int $columns): string
    {
        return $this->unpredict($data, [
            'Predictor' => ['t' => 'int', 'v' => $predictor],
            'Columns' => ['t' => 'int', 'v' => $columns],
            'Colors' => ['t' => 'int', 'v' => 1],
            'BitsPerComponent' => ['t' => 'int', 'v' => 8],
        ]);
    }

    /**
     * @return array{ok:bool,pdf:string,error:string,pages:int,changed:bool,encrypted:bool}
     */
    public function run(): array
    {
        $start = $this->findStartxref();
        if ($start === null) {
            if (!str_contains($this->b, '/ObjStm') && !preg_match('#/Type\s*/XRef#', $this->b)) {
                return $this->ok($this->b, false);
            }
            throw new FlowEsignPdfException('trasig');
        }
        $needs = false;
        $trailer = null;
        $offset = $start;
        $guard = 0;
        while ($offset > 0 && $guard < 48) {
            $guard++;
            $this->i = $offset;
            $this->skip();
            if ($this->startsWith('xref')) {
                $section = $this->parseClassic();
            } else {
                $section = $this->parseXrefObject();
                $needs = true;
            }
            if ($trailer === null) {
                $trailer = $section['trailer'];
            }
            foreach ($section['entries'] as $num => $ent) {
                if (!isset($this->map[$num])) {
                    $this->map[$num] = $ent;
                }
                if ($ent[0] === 'c') {
                    $needs = true;
                }
            }
            $hybrid = $this->intOf($section['trailer'], 'XRefStm');
            if ($hybrid !== null && $hybrid > 0) {
                $needs = true;
                $saved = $this->i;
                $this->i = $hybrid;
                $this->skip();
                $extra = $this->parseXrefObject();
                $this->i = $saved;
                foreach ($extra['entries'] as $num => $ent) {
                    if (!isset($this->map[$num])) {
                        $this->map[$num] = $ent;
                    }
                    if ($ent[0] === 'c') {
                        $needs = true;
                    }
                }
            }
            $prev = $this->intOf($section['trailer'], 'Prev');
            if ($prev !== null && $prev > 0) {
                $needs = true;
            }
            $offset = $prev !== null && $prev > 0 && $prev !== $offset ? $prev : 0;
        }
        if (!is_array($trailer) || ($trailer['t'] ?? '') !== 'dict') {
            throw new FlowEsignPdfException('trailer');
        }
        if (isset($trailer['v']['Encrypt'])) {
            throw new FlowEsignPdfException('krypterad', 415);
        }
        if (!$needs) {
            return $this->ok($this->b, false);
        }
        $chunks = $this->emitObjects();
        $pdf = $this->writeClassic($chunks, $trailer);
        if (!flow_esign_pdf_classic_xref($pdf)) {
            throw new FlowEsignPdfException('xref');
        }

        return $this->ok($pdf, true);
    }

    /**
     * @return array{ok:bool,pdf:string,error:string,pages:int,changed:bool,encrypted:bool}
     */
    private function ok(string $pdf, bool $changed): array
    {
        return [
            'ok' => true,
            'pdf' => $pdf,
            'error' => '',
            'pages' => flow_esign_pdf_count_pages($pdf),
            'changed' => $changed,
            'encrypted' => false,
        ];
    }

    private function findStartxref(): ?int
    {
        $pos = strrpos($this->b, 'startxref');
        if ($pos === false) {
            return null;
        }
        $this->i = $pos + 9;
        $off = $this->readInt();
        if ($off <= 0 || $off >= $this->n) {
            throw new FlowEsignPdfException('startxref');
        }

        return $off;
    }

    /**
     * @return array{entries:array<int,array{0:string,1:int,2:int}>,trailer:array<string,mixed>}
     */
    private function parseClassic(): array
    {
        if (!$this->keyword('xref')) {
            throw new FlowEsignPdfException('xref');
        }
        $entries = [];
        while (true) {
            $this->skip();
            if ($this->startsWith('trailer')) {
                break;
            }
            $start = $this->readInt();
            $count = $this->readInt();
            if ($count < 0 || $count > 2000000) {
                throw new FlowEsignPdfException('xref-count');
            }
            for ($k = 0; $k < $count; $k++) {
                $off = $this->readInt();
                $gen = $this->readInt();
                $this->skip();
                $flag = $this->b[$this->i] ?? 'f';
                $this->i++;
                $entries[$start + $k] = [$flag === 'n' ? 'n' : 'f', $off, $gen];
            }
        }
        if (!$this->keyword('trailer')) {
            throw new FlowEsignPdfException('trailer');
        }
        $trailer = $this->value();
        if (($trailer['t'] ?? '') !== 'dict') {
            throw new FlowEsignPdfException('trailer');
        }

        return ['entries' => $entries, 'trailer' => $trailer];
    }

    /**
     * @return array{entries:array<int,array{0:string,1:int,2:int}>,trailer:array<string,mixed>}
     */
    private function parseXrefObject(): array
    {
        $this->skip();
        $this->readInt();
        $this->readInt();
        $this->skip();
        if (!$this->keyword('obj')) {
            throw new FlowEsignPdfException('xref-obj');
        }
        $dict = $this->value();
        if (($dict['t'] ?? '') !== 'dict') {
            throw new FlowEsignPdfException('xref-dict');
        }
        $type = $dict['v']['Type'] ?? null;
        if (!is_array($type) || ($type['t'] ?? '') !== 'name' || ($type['v'] ?? '') !== 'XRef') {
            throw new FlowEsignPdfException('xref-type');
        }
        if (isset($dict['v']['Encrypt'])) {
            throw new FlowEsignPdfException('krypterad', 415);
        }
        $this->skip();
        if (!$this->keyword('stream')) {
            throw new FlowEsignPdfException('xref-stream');
        }
        $this->eatEol();
        $len = $this->resolveLength($dict['v']['Length'] ?? null);
        if ($this->i + $len > $this->n) {
            throw new FlowEsignPdfException('xref-len');
        }
        $raw = substr($this->b, $this->i, $len);
        $this->i += $len;
        $decoded = $this->decodeStream($raw, $dict['v']);
        $entries = $this->xrefEntries($decoded, $dict['v']);

        return ['entries' => $entries, 'trailer' => $dict];
    }

    /**
     * @param array<string, mixed> $dict
     * @return array<int, array{0:string,1:int,2:int}>
     */
    private function xrefEntries(string $data, array $dict): array
    {
        $wNode = $dict['W'] ?? null;
        if (!is_array($wNode) || ($wNode['t'] ?? '') !== 'arr') {
            throw new FlowEsignPdfException('W');
        }
        $ws = [];
        foreach ($wNode['v'] as $part) {
            $ws[] = $this->nodeInt($part) ?? 0;
        }
        if (count($ws) < 3) {
            throw new FlowEsignPdfException('W');
        }
        $w1 = $ws[0];
        $w2 = $ws[1];
        $w3 = $ws[2];
        $width = $w1 + $w2 + $w3;
        if ($width < 1) {
            throw new FlowEsignPdfException('W');
        }
        $size = $this->intOfNode($dict['Size'] ?? null);
        if ($size === null) {
            throw new FlowEsignPdfException('Size');
        }
        $ranges = [[0, $size]];
        $index = $dict['Index'] ?? null;
        if (is_array($index) && ($index['t'] ?? '') === 'arr') {
            $nums = [];
            foreach ($index['v'] as $part) {
                $nums[] = $this->nodeInt($part) ?? 0;
            }
            $ranges = [];
            for ($p = 0; $p + 1 < count($nums); $p += 2) {
                $ranges[] = [$nums[$p], $nums[$p + 1]];
            }
        }
        $entries = [];
        $pos = 0;
        $n = strlen($data);
        foreach ($ranges as [$start, $count]) {
            for ($k = 0; $k < $count; $k++) {
                if ($pos + $width > $n) {
                    throw new FlowEsignPdfException('xref-row');
                }
                $type = $w1 === 0 ? 1 : $this->be($data, $pos, $w1);
                $a = $w2 === 0 ? 0 : $this->be($data, $pos + $w1, $w2);
                $b = $w3 === 0 ? 0 : $this->be($data, $pos + $w1 + $w2, $w3);
                $pos += $width;
                $num = $start + $k;
                if ($type === 0) {
                    $entries[$num] = ['f', 0, $b];
                } elseif ($type === 1) {
                    $entries[$num] = ['n', $a, $b];
                } elseif ($type === 2) {
                    $entries[$num] = ['c', $a, $b];
                }
            }
        }

        return $entries;
    }

    /**
     * @return array<int, string>
     */
    private function emitObjects(): array
    {
        $chunks = [];
        ksort($this->map);
        foreach ($this->map as $num => $ent) {
            if ($num <= 0 || $ent[0] === 'f') {
                continue;
            }
            if ($ent[0] === 'c') {
                $body = $this->compressedBody($ent[1], $ent[2]);
                $chunks[$num] = $num . " 0 obj\n" . trim($body) . "\nendobj\n";
                continue;
            }
            $raw = $this->capture((int) $ent[1]);
            if ($this->isSkippedObject($raw)) {
                continue;
            }
            $chunks[$num] = rtrim($raw) . "\n";
        }
        if ($chunks === []) {
            throw new FlowEsignPdfException('tom');
        }

        return $chunks;
    }

    private function isSkippedObject(string $raw): bool
    {
        return preg_match('#/Type\s*/(?:ObjStm|XRef)\b#', $raw) === 1;
    }

    private function compressedBody(int $stmNum, int $index): string
    {
        $bodies = $this->objectStreamBodies($stmNum);
        if (!isset($bodies[$index])) {
            throw new FlowEsignPdfException('objstm');
        }

        return $bodies[$index];
    }

    /**
     * @return array<int, string>
     */
    private function objectStreamBodies(int $stmNum): array
    {
        if (isset($this->objStmCache[$stmNum])) {
            $packed = $this->objStmCache[$stmNum];

            return $packed === '' ? [] : unserialize($packed);
        }
        $ent = $this->map[$stmNum] ?? null;
        if (!is_array($ent) || $ent[0] !== 'n') {
            throw new FlowEsignPdfException('objstm-ref');
        }
        $saved = $this->i;
        $this->i = (int) $ent[1];
        $this->skip();
        $this->readInt();
        $this->readInt();
        $this->skip();
        if (!$this->keyword('obj')) {
            throw new FlowEsignPdfException('objstm-obj');
        }
        $dict = $this->value();
        if (($dict['t'] ?? '') !== 'dict') {
            throw new FlowEsignPdfException('objstm-dict');
        }
        $this->skip();
        if (!$this->keyword('stream')) {
            throw new FlowEsignPdfException('objstm-stream');
        }
        $this->eatEol();
        $len = $this->resolveLength($dict['v']['Length'] ?? null);
        $raw = substr($this->b, $this->i, $len);
        $decoded = $this->decodeStream($raw, $dict['v']);
        $this->i = $saved;
        $count = $this->intOf($dict, 'N');
        $first = $this->intOf($dict, 'First');
        if ($count === null || $first === null || $count < 0 || $first < 0 || $first > strlen($decoded)) {
            throw new FlowEsignPdfException('objstm-head');
        }
        $header = substr($decoded, 0, $first);
        preg_match_all('/\d+/', $header, $nums);
        $pairs = $nums[0] ?? [];
        $bodies = [];
        for ($k = 0; $k < $count; $k++) {
            $rel = (int) ($pairs[$k * 2 + 1] ?? -1);
            if ($rel < 0) {
                throw new FlowEsignPdfException('objstm-pair');
            }
            $from = $first + $rel;
            $to = $k + 1 < $count ? $first + (int) ($pairs[($k + 1) * 2 + 1] ?? strlen($decoded)) : strlen($decoded);
            if ($from < 0 || $to < $from || $to > strlen($decoded)) {
                throw new FlowEsignPdfException('objstm-slice');
            }
            $bodies[$k] = substr($decoded, $from, $to - $from);
        }
        $this->objStmCache[$stmNum] = serialize($bodies);

        return $bodies;
    }

    private function capture(int $offset): string
    {
        if ($offset < 0 || $offset >= $this->n) {
            throw new FlowEsignPdfException('offset');
        }
        $saved = $this->i;
        $this->i = $offset;
        $this->skip();
        $start = $this->i;
        $this->readInt();
        $this->readInt();
        $this->skip();
        if (!$this->keyword('obj')) {
            $this->i = $saved;
            throw new FlowEsignPdfException('obj');
        }
        $value = $this->value();
        $this->skip();
        if (($value['t'] ?? '') === 'dict' && $this->startsWith('stream')) {
            $this->keyword('stream');
            $this->eatEol();
            $len = $this->resolveLength($value['v']['Length'] ?? null);
            if ($this->i + $len > $this->n) {
                throw new FlowEsignPdfException('stream-len');
            }
            $this->i += $len;
            $this->skip();
            if (!$this->keyword('endstream')) {
                throw new FlowEsignPdfException('endstream');
            }
            $this->skip();
        }
        if (!$this->keyword('endobj')) {
            $this->i = $saved;
            throw new FlowEsignPdfException('endobj');
        }
        $raw = substr($this->b, $start, $this->i - $start);
        $this->i = $saved;

        return $raw;
    }

    /**
     * @param array<int, string> $chunks
     * @param array<string, mixed> $trailer
     */
    private function writeClassic(array $chunks, array $trailer): string
    {
        $root = $trailer['v']['Root'] ?? null;
        if (!is_array($root) || ($root['t'] ?? '') !== 'ref') {
            throw new FlowEsignPdfException('root');
        }
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        $gens = [];
        ksort($chunks);
        foreach ($chunks as $num => $chunk) {
            $offsets[$num] = strlen($out);
            if (preg_match('/^\d+\s+(\d+)\s+obj/', $chunk, $m) === 1) {
                $gens[$num] = (int) $m[1];
            } else {
                $gens[$num] = 0;
            }
            $out .= $chunk;
            if (!str_ends_with($chunk, "\n")) {
                $out .= "\n";
            }
        }
        $size = max(array_keys($offsets)) + 1;
        $xrefAt = strlen($out);
        $out .= 'xref' . "\n" . '0 ' . $size . "\n";
        $out .= sprintf("%010d %05d f \n", 0, 65535);
        for ($num = 1; $num < $size; $num++) {
            if (isset($offsets[$num])) {
                $out .= sprintf("%010d %05d n \n", $offsets[$num], $gens[$num] ?? 0);
            } else {
                $out .= sprintf("%010d %05d f \n", 0, 0);
            }
        }
        $rootNum = (int) $root['v'][0];
        $rootGen = (int) $root['v'][1];
        $out .= "trailer\n<< /Size " . $size . ' /Root ' . $rootNum . ' ' . $rootGen . ' R';
        $info = $trailer['v']['Info'] ?? null;
        if (is_array($info) && ($info['t'] ?? '') === 'ref') {
            $out .= ' /Info ' . (int) $info['v'][0] . ' ' . (int) $info['v'][1] . ' R';
        }
        $out .= " >>\nstartxref\n" . $xrefAt . "\n%%EOF\n";

        return $out;
    }

    /**
     * @param array<string, mixed> $dict
     */
    private function decodeStream(string $data, array $dict): string
    {
        $filters = $this->filterList($dict['Filter'] ?? null);
        $parms = $this->parmList($dict['DecodeParms'] ?? ($dict['DP'] ?? null), count($filters));
        if ($filters === []) {
            $extra = $parms[0] ?? null;
            if (is_array($extra)) {
                $data = $this->unpredict($data, $extra);
            }

            return $data;
        }
        foreach ($filters as $idx => $name) {
            if ($name === 'FlateDecode' || $name === 'Fl') {
                $data = $this->flate($data);
            } elseif ($name === 'ASCIIHexDecode' || $name === 'AHx') {
                $data = $this->asciiHex($data);
            } elseif ($name === 'ASCII85Decode' || $name === 'A85') {
                $data = $this->ascii85($data);
            } else {
                throw new FlowEsignPdfException('filter');
            }
            $parm = $parms[$idx] ?? null;
            if (is_array($parm)) {
                $data = $this->unpredict($data, $parm);
            }
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function filterList(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        if (($node['t'] ?? '') === 'name') {
            return [(string) $node['v']];
        }
        if (($node['t'] ?? '') !== 'arr') {
            return [];
        }
        $out = [];
        foreach ($node['v'] as $part) {
            if (is_array($part) && ($part['t'] ?? '') === 'name') {
                $out[] = (string) $part['v'];
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>|null>
     */
    private function parmList(mixed $node, int $count): array
    {
        if (!is_array($node)) {
            return array_fill(0, max(1, $count), null);
        }
        if (($node['t'] ?? '') === 'dict') {
            return [$node['v']];
        }
        if (($node['t'] ?? '') === 'arr') {
            $out = [];
            foreach ($node['v'] as $part) {
                $out[] = is_array($part) && ($part['t'] ?? '') === 'dict' ? $part['v'] : null;
            }

            return $out;
        }

        return array_fill(0, max(1, $count), null);
    }

    /**
     * @param array<string, mixed> $parms
     */
    private function unpredict(string $data, array $parms): string
    {
        $pred = $this->intOfNode($parms['Predictor'] ?? null) ?? 1;
        if ($pred <= 1) {
            return $data;
        }
        $cols = $this->intOfNode($parms['Columns'] ?? null) ?? 1;
        $colors = $this->intOfNode($parms['Colors'] ?? null) ?? 1;
        $bpc = $this->intOfNode($parms['BitsPerComponent'] ?? null) ?? 8;
        if ($cols < 1 || $colors < 1 || $bpc < 1) {
            throw new FlowEsignPdfException('pred');
        }
        if ($pred === 2) {
            return $this->tiff($data, $cols, $colors, $bpc);
        }
        if ($pred >= 10) {
            $rowLen = (int) (($cols * $colors * $bpc + 7) / 8);
            $bpp = max(1, (int) (($colors * $bpc + 7) / 8));

            return $this->png($data, $rowLen, $bpp);
        }

        return $data;
    }

    private function tiff(string $data, int $cols, int $colors, int $bpc): string
    {
        if ($bpc !== 8) {
            throw new FlowEsignPdfException('tiff');
        }
        $rowLen = $cols * $colors;
        $n = strlen($data);
        if ($rowLen < 1 || $n % $rowLen !== 0) {
            throw new FlowEsignPdfException('tiff');
        }
        $out = '';
        for ($off = 0; $off < $n; $off += $rowLen) {
            $prev = array_fill(0, $colors, 0);
            for ($c = 0; $c < $rowLen; $c++) {
                $val = (ord($data[$off + $c]) + $prev[$c % $colors]) & 255;
                $prev[$c % $colors] = $val;
                $out .= chr($val);
            }
        }

        return $out;
    }

    private function png(string $data, int $rowLen, int $bpp): string
    {
        if ($rowLen < 1) {
            throw new FlowEsignPdfException('png');
        }
        $out = '';
        $prev = array_fill(0, $rowLen, 0);
        $i = 0;
        $n = strlen($data);
        while ($i < $n) {
            $filter = ord($data[$i]);
            $i++;
            if ($i + $rowLen > $n) {
                throw new FlowEsignPdfException('png');
            }
            $cur = [];
            for ($c = 0; $c < $rowLen; $c++) {
                $x = ord($data[$i + $c]);
                $left = $c >= $bpp ? $cur[$c - $bpp] : 0;
                $up = $prev[$c];
                $ul = $c >= $bpp ? $prev[$c - $bpp] : 0;
                $val = match ($filter) {
                    0 => $x,
                    1 => ($x + $left) & 255,
                    2 => ($x + $up) & 255,
                    3 => ($x + intdiv($left + $up, 2)) & 255,
                    4 => ($x + $this->paeth($left, $up, $ul)) & 255,
                    default => throw new FlowEsignPdfException('png-filter'),
                };
                $cur[$c] = $val;
            }
            $i += $rowLen;
            $prev = $cur;
            foreach ($cur as $val) {
                $out .= chr($val);
            }
        }

        return $out;
    }

    private function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }
        if ($pb <= $pc) {
            return $b;
        }

        return $c;
    }

    private function flate(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $cap = 16 * 1024 * 1024;
        $chunks = [
            [ZLIB_ENCODING_DEFLATE, $data],
            [ZLIB_ENCODING_RAW, $data],
        ];
        if (strlen($data) > 2) {
            $chunks[] = [ZLIB_ENCODING_RAW, substr($data, 2)];
        }
        if (strlen($data) > 6) {
            $chunks[] = [ZLIB_ENCODING_RAW, substr($data, 2, -4)];
        }
        foreach ($chunks as [$encoding, $chunk]) {
            $out = $this->flateLimited($chunk, $encoding, $cap);
            if (is_string($out) && $out !== '') {
                return $out;
            }
            if ($out === false) {
                throw new FlowEsignPdfException('flate');
            }
        }
        throw new FlowEsignPdfException('flate');
    }

    /**
     * Uppackning med tak ($cap). gzuncompress släpper igenom gränsen.
     */
    private function flateLimited(string $raw, int $encoding, int $cap): string|false|null
    {
        if ($cap < 1 || !function_exists('inflate_init') || !function_exists('inflate_add')) {
            $fallback = $encoding === ZLIB_ENCODING_RAW ? @gzinflate($raw, $cap) : @gzuncompress($raw, $cap);
            if (!is_string($fallback)) {
                return null;
            }
            if (strlen($fallback) > $cap) {
                return false;
            }

            return $fallback;
        }
        $ctx = @inflate_init($encoding);
        if ($ctx === false) {
            return null;
        }
        $parts = [];
        $total = 0;
        $len = strlen($raw);
        $offset = 0;
        while ($offset < $len) {
            $piece = @inflate_add($ctx, substr($raw, $offset, 64), ZLIB_SYNC_FLUSH);
            $offset += 64;
            if (!is_string($piece)) {
                return null;
            }
            $total += strlen($piece);
            if ($total > $cap) {
                return false;
            }
            if ($piece !== '') {
                $parts[] = $piece;
            }
        }
        $tail = @inflate_add($ctx, '', ZLIB_FINISH);
        if (!is_string($tail)) {
            return null;
        }
        $total += strlen($tail);
        if ($total > $cap) {
            return false;
        }
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return implode('', $parts);
    }

    private function asciiHex(string $data): string
    {
        $hex = preg_replace('/\s+|%.*?(\r\n|\r|\n)/', '', $data) ?? '';
        $end = strpos($hex, '>');
        if ($end !== false) {
            $hex = substr($hex, 0, $end);
        }
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $out = hex2bin($hex);
        if ($out === false) {
            throw new FlowEsignPdfException('hex');
        }

        return $out;
    }

    private function ascii85(string $data): string
    {
        $end = strpos($data, '~>');
        $src = $end === false ? $data : substr($data, 0, $end);
        $src = preg_replace('/\s+/', '', $src) ?? '';
        $out = '';
        $len = strlen($src);
        $i = 0;
        while ($i < $len) {
            if ($src[$i] === 'z') {
                $out .= "\0\0\0\0";
                $i++;
                continue;
            }
            $chunk = substr($src, $i, 5);
            $i += strlen($chunk);
            $width = strlen($chunk);
            $chunk = str_pad($chunk, 5, 'u');
            $value = 0;
            for ($c = 0; $c < 5; $c++) {
                $code = ord($chunk[$c]) - 33;
                if ($code < 0 || $code > 84) {
                    throw new FlowEsignPdfException('a85');
                }
                $value = $value * 85 + $code;
            }
            $bytes = chr(($value >> 24) & 255)
                . chr(($value >> 16) & 255)
                . chr(($value >> 8) & 255)
                . chr($value & 255);
            $out .= substr($bytes, 0, max(0, $width - 1));
        }

        return $out;
    }

    private function resolveLength(mixed $node): int
    {
        $direct = $this->nodeInt($node);
        if ($direct !== null && $direct >= 0) {
            return $direct;
        }
        if (!is_array($node) || ($node['t'] ?? '') !== 'ref') {
            throw new FlowEsignPdfException('length');
        }
        $num = (int) $node['v'][0];
        $ent = $this->map[$num] ?? null;
        if (!is_array($ent) || $ent[0] !== 'n') {
            throw new FlowEsignPdfException('length-ref');
        }
        $saved = $this->i;
        $this->i = (int) $ent[1];
        $this->skip();
        $this->readInt();
        $this->readInt();
        $this->skip();
        if (!$this->keyword('obj')) {
            $this->i = $saved;
            throw new FlowEsignPdfException('length-obj');
        }
        $value = $this->value();
        $this->i = $saved;
        $len = $this->nodeInt($value);
        if ($len === null || $len < 0) {
            throw new FlowEsignPdfException('length');
        }

        return $len;
    }

    /**
     * @return array<string, mixed>
     */
    private function value(): array
    {
        $this->skip();
        if ($this->i >= $this->n) {
            throw new FlowEsignPdfException('eof');
        }
        $c = $this->b[$this->i];
        if ($c === '/') {
            return ['t' => 'name', 'v' => $this->name()];
        }
        if ($c === '(') {
            return ['t' => 'str', 'v' => $this->literal()];
        }
        if ($c === '<') {
            if (($this->b[$this->i + 1] ?? '') === '<') {
                return ['t' => 'dict', 'v' => $this->dict()];
            }

            return ['t' => 'str', 'v' => $this->hexString()];
        }
        if ($c === '[') {
            return ['t' => 'arr', 'v' => $this->arr()];
        }
        if ($c === '+' || $c === '-' || $c === '.' || ctype_digit($c)) {
            return $this->numberOrRef();
        }
        if ($this->keyword('true')) {
            return ['t' => 'bool', 'v' => true];
        }
        if ($this->keyword('false')) {
            return ['t' => 'bool', 'v' => false];
        }
        if ($this->keyword('null')) {
            return ['t' => 'null', 'v' => null];
        }
        throw new FlowEsignPdfException('token');
    }

    /**
     * @return array<string, mixed>
     */
    private function dict(): array
    {
        $this->i += 2;
        $out = [];
        while (true) {
            $this->skip();
            if ($this->startsWith('>>')) {
                $this->i += 2;

                return $out;
            }
            if (($this->b[$this->i] ?? '') !== '/') {
                throw new FlowEsignPdfException('dict');
            }
            $key = $this->name();
            $out[$key] = $this->value();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function arr(): array
    {
        $this->i++;
        $out = [];
        while (true) {
            $this->skip();
            if ($this->startsWith(']')) {
                $this->i++;

                return $out;
            }
            $out[] = $this->value();
        }
    }

    private function name(): string
    {
        $this->i++;
        $out = '';
        while ($this->i < $this->n) {
            $c = $this->b[$this->i];
            if (str_contains(" \n\r\t\f\0<>[](){}/%", $c)) {
                break;
            }
            $this->i++;
            if ($c === '#' && $this->i + 1 < $this->n) {
                $hex = substr($this->b, $this->i, 2);
                if (ctype_xdigit($hex)) {
                    $out .= chr(hexdec($hex));
                    $this->i += 2;
                    continue;
                }
            }
            $out .= $c;
        }

        return $out;
    }

    private function literal(): string
    {
        $this->i++;
        $out = '';
        $depth = 1;
        while ($this->i < $this->n && $depth > 0) {
            $c = $this->b[$this->i];
            $this->i++;
            if ($c === '\\') {
                $n = $this->b[$this->i] ?? '';
                $this->i++;
                $out .= match ($n) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\f",
                    '(' => '(',
                    ')' => ')',
                    '\\' => '\\',
                    "\r" => ($this->b[$this->i] ?? '') === "\n" ? ($this->i++ ? '' : '') : '',
                    "\n" => '',
                    default => ctype_digit($n) ? $this->octal($n) : $n,
                };
                continue;
            }
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $out .= $c;
        }

        return $out;
    }

    private function octal(string $first): string
    {
        $digits = $first;
        for ($k = 0; $k < 2; $k++) {
            $c = $this->b[$this->i] ?? '';
            if ($c === '' || !ctype_digit($c) || ord($c) > ord('7')) {
                break;
            }
            $digits .= $c;
            $this->i++;
        }

        return chr(octdec($digits) & 255);
    }

    private function hexString(): string
    {
        $this->i++;
        $hex = '';
        while ($this->i < $this->n) {
            $c = $this->b[$this->i];
            $this->i++;
            if ($c === '>') {
                break;
            }
            if (ctype_xdigit($c)) {
                $hex .= $c;
            }
        }
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $out = hex2bin($hex);

        return $out === false ? '' : $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function numberOrRef(): array
    {
        $num = $this->readNumber();
        $mark = $this->i;
        $this->skip();
        if (is_int($num) && $this->i < $this->n && (ctype_digit($this->b[$this->i]) || $this->b[$this->i] === '+' || $this->b[$this->i] === '-')) {
            $gen = $this->readInt();
            $this->skip();
            if ($this->keyword('R')) {
                return ['t' => 'ref', 'v' => [$num, $gen]];
            }
        }
        $this->i = $mark;
        if (is_int($num)) {
            return ['t' => 'int', 'v' => $num];
        }

        return ['t' => 'real', 'v' => $num];
    }

    private function readNumber(): int|float
    {
        $start = $this->i;
        if (($this->b[$this->i] ?? '') === '+' || ($this->b[$this->i] ?? '') === '-') {
            $this->i++;
        }
        $dot = false;
        while ($this->i < $this->n) {
            $c = $this->b[$this->i];
            if (ctype_digit($c)) {
                $this->i++;
                continue;
            }
            if ($c === '.' && !$dot) {
                $dot = true;
                $this->i++;
                continue;
            }
            break;
        }
        $raw = substr($this->b, $start, $this->i - $start);
        if ($dot) {
            return (float) $raw;
        }

        return (int) $raw;
    }

    private function readInt(): int
    {
        $this->skip();
        $num = $this->readNumber();
        if (is_float($num)) {
            throw new FlowEsignPdfException('int');
        }

        return $num;
    }

    /**
     * @param array<string, mixed> $dictNode
     */
    private function intOf(array $dictNode, string $key): ?int
    {
        if (($dictNode['t'] ?? '') !== 'dict') {
            return null;
        }

        return $this->intOfNode($dictNode['v'][$key] ?? null);
    }

    private function intOfNode(mixed $node): ?int
    {
        return $this->nodeInt($node);
    }

    private function nodeInt(mixed $node): ?int
    {
        if (!is_array($node)) {
            return null;
        }
        if (($node['t'] ?? '') === 'int') {
            return (int) $node['v'];
        }
        if (($node['t'] ?? '') === 'real') {
            return (int) $node['v'];
        }

        return null;
    }

    private function be(string $data, int $offset, int $width): int
    {
        $n = 0;
        for ($k = 0; $k < $width; $k++) {
            $n = ($n << 8) | ord($data[$offset + $k]);
        }

        return $n;
    }

    private function keyword(string $word): bool
    {
        $len = strlen($word);
        if (substr($this->b, $this->i, $len) !== $word) {
            return false;
        }
        $after = $this->b[$this->i + $len] ?? '';
        if ($after !== '' && !str_contains(" \n\r\t\f\0<>[](){}/%", $after)) {
            return false;
        }
        $this->i += $len;

        return true;
    }

    private function startsWith(string $word): bool
    {
        return substr($this->b, $this->i, strlen($word)) === $word;
    }

    private function skip(): void
    {
        while ($this->i < $this->n) {
            $c = $this->b[$this->i];
            if ($c === '%') {
                $this->i++;
                while ($this->i < $this->n && $this->b[$this->i] !== "\n" && $this->b[$this->i] !== "\r") {
                    $this->i++;
                }
                continue;
            }
            if ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\0") {
                $this->i++;
                continue;
            }
            break;
        }
    }

    private function eatEol(): void
    {
        if (($this->b[$this->i] ?? '') === "\r") {
            $this->i++;
        }
        if (($this->b[$this->i] ?? '') === "\n") {
            $this->i++;
        }
    }
}
