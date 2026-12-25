<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Minsta QR-kodaren för MFA-registreringen (otpauth-länken): byte-läge, felrättning M, version 1–10 (högst 213 byte).
 * Ingen extern tjänst och inget bibliotek: hemligheten lämnar aldrig servern för att ritas.
 * shortcut: bara version 1–10 och nivå M, räcker för otpauth-länkar; byggs ut om längre text behövs.
 */

/** [antal felrättningsord per block, block i grupp 1, dataord per block i grupp 1, block i grupp 2, dataord i grupp 2] för nivå M. */
const FLOW_QR_M = [
    1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0], 5 => [24, 2, 43, 0, 0],
    6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39], 9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44],
];
const FLOW_QR_ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

function flow_qr_gf_mul(int $x, int $y): int
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
        $z ^= (($y >> $i) & 1) * $x;
    }

    return $z;
}

/** @param list<int> $data @return list<int> Reed–Solomon-felrättning med $n ord. */
function flow_qr_rs(array $data, int $n): array
{
    $div = array_fill(0, $n, 0);
    $div[$n - 1] = 1;
    $root = 1;
    for ($i = 0; $i < $n; $i++) {
        for ($j = 0; $j < $n; $j++) {
            $div[$j] = flow_qr_gf_mul($div[$j], $root);
            if ($j + 1 < $n) {
                $div[$j] ^= $div[$j + 1];
            }
        }
        $root = flow_qr_gf_mul($root, 2);
    }
    $res = array_fill(0, $n, 0);
    foreach ($data as $b) {
        $factor = $b ^ array_shift($res);
        $res[] = 0;
        for ($i = 0; $i < $n; $i++) {
            $res[$i] ^= flow_qr_gf_mul($div[$i], $factor);
        }
    }

    return $res;
}

/** @return list<list<bool>>|null Modulerna (rad, kolumn), true = mörk. Null när texten är för lång. */
function flow_qr_matrix(string $text): ?array
{
    $len = strlen($text);
    $ver = 0;
    foreach (FLOW_QR_M as $v => $t) {
        $cap = $t[1] * $t[2] + $t[3] * $t[4];
        if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= $cap * 8) {
            $ver = $v;
            break;
        }
    }
    if ($ver === 0) {
        return null;
    }
    [$ecn, $b1, $d1, $b2, $d2] = FLOW_QR_M[$ver];
    $cap = $b1 * $d1 + $b2 * $d2;
    $bits = '0100' . str_pad(decbin($len), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
    }
    $bits .= str_repeat('0', min(4, $cap * 8 - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $words = array_map('bindec', str_split($bits, 8));
    for ($pad = 0xEC; count($words) < $cap; $pad ^= 0xEC ^ 0x11) {
        $words[] = $pad;
    }
    $blocks = [];
    $off = 0;
    foreach ([[$b1, $d1], [$b2, $d2]] as [$count, $size]) {
        for ($i = 0; $i < $count; $i++) {
            $blocks[] = array_slice($words, $off, $size);
            $off += $size;
        }
    }
    $stream = [];
    for ($i = 0; $i < max($d1, $d2); $i++) {
        foreach ($blocks as $blk) {
            if ($i < count($blk)) {
                $stream[] = $blk[$i];
            }
        }
    }
    $ecs = array_map(static fn (array $blk): array => flow_qr_rs($blk, $ecn), $blocks);
    for ($i = 0; $i < $ecn; $i++) {
        foreach ($ecs as $ec) {
            $stream[] = $ec[$i];
        }
    }

    $size = 17 + 4 * $ver;
    $m = array_fill(0, $size, array_fill(0, $size, false));
    $fn = $m;
    $set = static function (int $x, int $y, bool $dark) use (&$m, &$fn): void {
        $m[$y][$x] = $dark;
        $fn[$y][$x] = true;
    };
    for ($i = 0; $i < $size; $i++) {
        $set(6, $i, $i % 2 === 0);
        $set($i, 6, $i % 2 === 0);
    }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $d = max(abs($dx), abs($dy));
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                    $set($x, $y, $d !== 2 && $d !== 4);
                }
            }
        }
    }
    $al = FLOW_QR_ALIGN[$ver];
    $last = count($al) - 1;
    foreach ($al as $i => $ax) {
        foreach ($al as $j => $ay) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                continue;
            }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }
    $format = static function (int $mask) use ($set, $size): void {
        $data = $mask; // nivå M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, $bit($i));
        }
        $set(8, 7, $bit(6));
        $set(8, 8, $bit(7));
        $set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $size - 15 + $i, $bit($i));
        }
        $set(8, $size - 8, true);
    };
    $format(0);
    if ($ver >= 7) {
        $rem = $ver;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $vbits = ($ver << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($vbits >> $i) & 1) === 1;
            $a = $size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $set($a, $b, $dark);
            $set($b, $a, $dark);
        }
    }
    $i = 0;
    $total = count($stream) * 8;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        for ($vert = 0; $vert < $size; $vert++) {
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = (($right + 1) & 2) === 0 ? $size - 1 - $vert : $vert;
                if (!$fn[$y][$x] && $i < $total) {
                    $m[$y][$x] = (($stream[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $i++;
                }
            }
        }
    }

    $best = null;
    $bestScore = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $try = $m;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($fn[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $try[$y][$x] = !$try[$y][$x];
                }
            }
        }
        $keep = $m;
        $m = $try;
        $format($mask); // skriver formatbitarna i $m (samma referens som $set använder)
        $try = $m;
        $m = $keep;
        $score = flow_qr_penalty($try);
        if ($score < $bestScore) {
            $bestScore = $score;
            $best = $try;
        }
    }

    return $best;
}

/** Straffpoängen för maskvalet (regel 1, 2 och 4; regel 3 förenklad bort, maskvalet påverkar bara läsbarheten marginellt). */
function flow_qr_penalty(array $m): int
{
    $size = count($m);
    $score = 0;
    $dark = 0;
    for ($a = 0; $a < $size; $a++) {
        $runR = 1;
        $runC = 1;
        for ($b = 1; $b <= $size; $b++) {
            $endR = $b === $size || $m[$a][$b] !== $m[$a][$b - 1];
            $endC = $b === $size || $m[$b][$a] !== $m[$b - 1][$a];
            if ($endR) {
                $score += $runR >= 5 ? $runR - 2 : 0;
                $runR = 1;
            } else {
                $runR++;
            }
            if ($endC) {
                $score += $runC >= 5 ? $runC - 2 : 0;
                $runC = 1;
            } else {
                $runC++;
            }
        }
        for ($b = 0; $b < $size; $b++) {
            $dark += $m[$a][$b] ? 1 : 0;
            if ($a + 1 < $size && $b + 1 < $size && $m[$a][$b] === $m[$a][$b + 1] && $m[$a][$b] === $m[$a + 1][$b] && $m[$a][$b] === $m[$a + 1][$b + 1]) {
                $score += 3;
            }
        }
    }
    $total = $size * $size;

    return $score + 10 * max(0, (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1);
}

/** SVG med tyst zon, mörkt på vitt. Tom sträng när texten är för lång. */
function flow_qr_svg(string $text, int $px = 220): string
{
    $m = flow_qr_matrix($text);
    if ($m === null) {
        return '';
    }
    $n = count($m) + 8;
    $path = '';
    foreach ($m as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
            }
        }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px . '" viewBox="0 0 ' . $n . ' ' . $n . '" shape-rendering="crispEdges" role="img" aria-label="QR-kod för autentiseringsappen">'
        . '<rect width="' . $n . '" height="' . $n . '" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
}
