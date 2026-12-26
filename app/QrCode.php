<?php
declare(strict_types=1);

/**
 * Small QR code generator (ISO/IEC 18004): byte mode, error correction M, versions 1–20
 * (up to 666 bytes). Draws an inline SVG on this server, so the 2FA secret is never
 * sent to an image service.
 *
 *   echo QrCode::svg('otpauth://totp/...');
 */
final class QrCode
{
    /** Per version (index 1 = version 1), for error correction level M. */
    private const EC_PER_BLOCK = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26];
    private const BLOCKS       = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16];

    private int $version;
    private int $size;
    /** @var array<int, array<int, bool>> dark modules */
    private array $dark = [];
    /** @var array<int, array<int, bool>> modules that belong to patterns, not data */
    private array $fixed = [];

    public static function svg(string $text, string $label = 'QR code'): string
    {
        $qr   = new self($text);
        $path = '';
        for ($y = 0; $y < $qr->size; $y++) {
            for ($x = 0; $x < $qr->size; $x++) {
                if ($qr->dark[$y][$x]) {
                    $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        $full = $qr->size + 8;   // 4 modules of white border on each side are part of the standard
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $full . ' ' . $full . '" shape-rendering="crispEdges" role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '">'
            . '<rect width="' . $full . '" height="' . $full . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
    }

    /** Rows of booleans (true = dark), without border. */
    public static function matrix(string $text): array
    {
        return (new self($text))->dark;
    }

    private function __construct(string $text)
    {
        $len = strlen($text);
        for ($v = 1; ; $v++) {
            if ($v > 20) {
                throw new InvalidArgumentException('Text is too long for a QR code.');
            }
            $capacity = self::dataCodewords($v);
            if (4 + ($v < 10 ? 8 : 16) + $len * 8 <= $capacity * 8) {
                break;
            }
        }
        $this->version = $v;
        $this->size    = 17 + 4 * $v;
        $this->dark = $this->fixed = array_fill(0, $this->size, array_fill(0, $this->size, false));

        // ---- data bits: mode, length, bytes, terminator, padding ----
        $bits = '0100' . str_pad(decbin($len), $v < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach ($len ? str_split($text) : [] as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($data) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $data[] = $pad;
        }

        $this->drawPatterns();
        $this->drawData($this->withErrorCorrection($data));
        $this->applyBestMask();
    }

    private static function totalCodewords(int $v): int
    {
        $n = (16 * $v + 128) * $v + 64;
        if ($v >= 2) {
            $align = intdiv($v, 7) + 2;
            $n -= (25 * $align - 10) * $align - 55;
            $n -= $v >= 7 ? 36 : 0;
        }
        return intdiv($n, 8);
    }

    private static function dataCodewords(int $v): int
    {
        return self::totalCodewords($v) - self::EC_PER_BLOCK[$v] * self::BLOCKS[$v];
    }

    // ---------------------------------------------- Reed–Solomon

    private function withErrorCorrection(array $data): array
    {
        $ecLen   = self::EC_PER_BLOCK[$this->version];
        $blocks  = self::BLOCKS[$this->version];
        $total   = self::totalCodewords($this->version);
        $short   = $blocks - $total % $blocks;             // the first blocks hold one codeword less
        $dataLen = intdiv($total, $blocks) - $ecLen;

        // Generator polynomial: product of (x - 2^i).
        $gen = array_fill(0, $ecLen, 0);
        $gen[$ecLen - 1] = 1;
        for ($i = 0, $root = 1; $i < $ecLen; $i++, $root = self::multiply($root, 2)) {
            for ($j = 0; $j < $ecLen; $j++) {
                $gen[$j] = self::multiply($gen[$j], $root) ^ ($gen[$j + 1] ?? 0);
            }
        }

        $parts = $ecParts = [];
        for ($b = 0, $at = 0; $b < $blocks; $b++) {
            $part = array_slice($data, $at, $dataLen + ($b < $short ? 0 : 1));
            $at  += count($part);
            $rest = array_fill(0, $ecLen, 0);
            foreach ($part as $byte) {
                $factor = $byte ^ array_shift($rest);
                $rest[] = 0;
                foreach ($gen as $j => $g) {
                    $rest[$j] ^= self::multiply($g, $factor);
                }
            }
            $parts[]   = $part;
            $ecParts[] = $rest;
        }

        $out = [];   // interleave: first codeword of every block, then the second...
        for ($i = 0; $i <= $dataLen; $i++) {
            foreach ($parts as $p) {
                if (isset($p[$i])) {
                    $out[] = $p[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecParts as $p) {
                $out[] = $p[$i];
            }
        }
        return $out;
    }

    /** Multiplication in GF(2^8) with the QR polynomial 0x11D. */
    private static function multiply(int $a, int $b): int
    {
        for ($r = 0; $b > 0; $b >>= 1) {
            $r ^= ($b & 1) ? $a : 0;
            $a  = ($a << 1) ^ (($a >> 7) * 0x11D);
        }
        return $r;
    }

    // ---------------------------------------------- drawing

    private function set(int $x, int $y, bool $dark): void
    {
        $this->dark[$y][$x]  = $dark;
        $this->fixed[$y][$x] = true;
    }

    private function drawPatterns(): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) {              // timing lines
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {   // finder squares + white separator
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $ring = max(abs($dx), abs($dy));
                        $this->set($x, $y, $ring !== 2 && $ring !== 4);
                    }
                }
            }
        }
        $pos  = $this->alignmentPositions();       // alignment squares, except where finders are
        $last = count($pos) - 1;
        foreach ($pos as $i => $cy) {
            foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormat(0);                      // reserves the area; the real mask follows
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = $this->version << 12 | $rem;
            for ($i = 0; $i < 18; $i++) {
                $dark = (bool) (($bits >> $i) & 1);
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $count = intdiv($this->version, 7) + 2;
        $step  = (int) ceil(($this->version * 4 + 4) / ($count * 2 - 2)) * 2;
        $out   = [6];
        for ($i = $count - 2; $i >= 0; $i--) {
            $out[] = $this->size - 7 - $i * $step;
        }
        return $out;
    }

    /** Error correction level M (00) + mask, protected by a BCH code, in two places. */
    private function drawFormat(int $mask): void
    {
        $rem = $mask;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = ($mask << 10 | $rem) ^ 0x5412;
        $bit  = static fn (int $i): bool => (bool) (($bits >> $i) & 1);
        $n    = $this->size;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $n - 15 + $i, $bit($i));
        }
        $this->set(8, $n - 8, true);
    }

    /** Fill the free modules in the zigzag order of the standard. */
    private function drawData(array $codewords): void
    {
        $total = count($codewords) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($v = 0; $v < $this->size; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x  = $right - $j;
                    $up = (($right + 1) & 2) === 0;
                    $y  = $up ? $this->size - 1 - $v : $v;
                    if (!$this->fixed[$y][$x] && $i < $total) {
                        $this->dark[$y][$x] = (bool) (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1);
                        $i++;
                    }
                }
            }
        }
    }

    private function applyBestMask(): void
    {
        $plain = $this->dark;
        $best  = null;
        for ($m = 0; $m < 8; $m++) {
            $this->dark = $plain;
            $this->drawFormat($m);
            for ($y = 0; $y < $this->size; $y++) {
                for ($x = 0; $x < $this->size; $x++) {
                    if (!$this->fixed[$y][$x] && self::maskBit($m, $x, $y)) {
                        $this->dark[$y][$x] = !$this->dark[$y][$x];
                    }
                }
            }
            $score = $this->penalty();
            if ($best === null || $score < $best[0]) {
                $best = [$score, $this->dark];
            }
        }
        $this->dark = $best[1];
    }

    private static function maskBit(int $m, int $x, int $y): bool
    {
        return match ($m) {
            0 => ($x + $y) % 2,
            1 => $y % 2,
            2 => $x % 3,
            3 => ($x + $y) % 3,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2,
            5 => $x * $y % 2 + $x * $y % 3,
            6 => ($x * $y % 2 + $x * $y % 3) % 2,
            7 => (($x + $y) % 2 + $x * $y % 3) % 2,
        } === 0;
    }

    /** Lower is easier to scan: long runs, 2×2 blocks, finder look-alikes, uneven brightness. */
    private function penalty(): int
    {
        $n = $this->size;
        $score = $darkCount = 0;
        $rows = array_map(static fn ($r) => implode('', array_map(static fn ($d) => $d ? '1' : '0', $r)), $this->dark);
        $cols = [];
        for ($x = 0; $x < $n; $x++) {
            $cols[] = implode('', array_column($rows === [] ? [] : array_map('str_split', $rows), $x));
        }
        foreach (array_merge($rows, $cols) as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $run) {
                $score += strlen($run) - 2;
            }
            $score += 40 * (preg_match_all('/(?=00001011101)/', $line) + preg_match_all('/(?=10111010000)/', $line));
        }
        for ($y = 0; $y < $n; $y++) {
            $darkCount += substr_count($rows[$y], '1');
            for ($x = 0; $y < $n - 1 && $x < $n - 1; $x++) {
                $c = $rows[$y][$x];
                $score += $c === $rows[$y][$x + 1] && $c === $rows[$y + 1][$x] && $c === $rows[$y + 1][$x + 1] ? 3 : 0;
            }
        }
        return $score + 10 * (int) floor(abs($darkCount * 20 / ($n * $n) - 10));
    }
}
