<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * BLAKE3 (32-byte output) in plain PHP, after the reference implementation (github.com/BLAKE3-team/BLAKE3,
 * reference_impl). PHP has no BLAKE3, and Cloudflare Pages names uploaded files by a BLAKE3 hash. It is slow next to
 * native code (a few MB a second), so CloudflarePagesTransport caches the results.
 */
final class Blake3
{
    private const IV = [0x6A09E667, 0xBB67AE85, 0x3C6EF372, 0xA54FF53A, 0x510E527F, 0x9B05688C, 0x1F83D9AB, 0x5BE0CD19];
    private const CHUNK_START = 1;
    private const CHUNK_END = 2;
    private const PARENT = 4;
    private const ROOT = 8;
    private const CHUNK = 1024;
    private const BLOCK = 64;
    /** message word order of each of the 7 rounds (the permutation applied 0…6 times) */
    private static ?array $schedule = null;

    public static function hex(string $input): string
    {
        $chunks = max(1, (int) ceil(strlen($input) / self::CHUNK));
        $stack = [];
        for ($c = 0; $c < $chunks; $c++) {
            $chunk = substr($input, $c * self::CHUNK, self::CHUNK);
            $out = self::chunkOutput($chunk, $c);
            if ($c === $chunks - 1) {
                // the last chunk: merge up the stack; the top node is the root
                while ($stack !== []) {
                    $left = array_pop($stack);
                    $out = [self::IV, array_merge($left, self::cv($out)), 0, self::BLOCK, self::PARENT];
                }
                return self::rootHex($out);
            }
            $cv = self::cv($out);
            $total = $c + 1;
            while (($total & 1) === 0) {
                $cv = self::cv([self::IV, array_merge(array_pop($stack), $cv), 0, self::BLOCK, self::PARENT]);
                $total >>= 1;
            }
            $stack[] = $cv;
        }
        return '';
    }

    /** @return array{0: list<int>, 1: list<int>, 2: int, 3: int, 4: int} the chunk's last block, not yet compressed */
    private static function chunkOutput(string $chunk, int $counter): array
    {
        $cv = self::IV;
        $blocks = max(1, (int) ceil(strlen($chunk) / self::BLOCK));
        for ($b = 0; $b < $blocks; $b++) {
            $block = substr($chunk, $b * self::BLOCK, self::BLOCK);
            $len = strlen($block);
            $words = array_values(unpack('V16', str_pad($block, self::BLOCK, "\0")));
            $flags = ($b === 0 ? self::CHUNK_START : 0) | ($b === $blocks - 1 ? self::CHUNK_END : 0);
            if ($b === $blocks - 1) {
                return [$cv, $words, $counter, $len, $flags];
            }
            $cv = array_slice(self::compress($cv, $words, $counter, $len, $flags), 0, 8);
        }
        throw new \LogicException('unreachable');
    }

    /** @param array{0: list<int>, 1: list<int>, 2: int, 3: int, 4: int} $out @return list<int> */
    private static function cv(array $out): array
    {
        return array_slice(self::compress($out[0], $out[1], $out[2], $out[3], $out[4]), 0, 8);
    }

    /** @param array{0: list<int>, 1: list<int>, 2: int, 3: int, 4: int} $out */
    private static function rootHex(array $out): string
    {
        $w = self::compress($out[0], $out[1], 0, $out[3], $out[4] | self::ROOT);
        return bin2hex(pack('V8', ...array_slice($w, 0, 8)));
    }

    /**
     * @param list<int> $cv @param list<int> $m
     * @return list<int>
     */
    private static function compress(array $cv, array $m, int $counter, int $len, int $flags): array
    {
        self::$schedule ??= self::schedule();
        [$s0, $s1, $s2, $s3, $s4, $s5, $s6, $s7] = $cv;
        [$s8, $s9, $s10, $s11] = [self::IV[0], self::IV[1], self::IV[2], self::IV[3]];
        $s12 = $counter & 0xFFFFFFFF;
        $s13 = ($counter >> 32) & 0xFFFFFFFF;
        $s14 = $len;
        $s15 = $flags;
        foreach (self::$schedule as $o) {
            // columns
            $s0 = ($s0 + $s4 + $m[$o[0]]) & 0xFFFFFFFF; $s12 ^= $s0; $s12 = (($s12 >> 16) | ($s12 << 16)) & 0xFFFFFFFF;
            $s8 = ($s8 + $s12) & 0xFFFFFFFF; $s4 ^= $s8; $s4 = (($s4 >> 12) | ($s4 << 20)) & 0xFFFFFFFF;
            $s0 = ($s0 + $s4 + $m[$o[1]]) & 0xFFFFFFFF; $s12 ^= $s0; $s12 = (($s12 >> 8) | ($s12 << 24)) & 0xFFFFFFFF;
            $s8 = ($s8 + $s12) & 0xFFFFFFFF; $s4 ^= $s8; $s4 = (($s4 >> 7) | ($s4 << 25)) & 0xFFFFFFFF;

            $s1 = ($s1 + $s5 + $m[$o[2]]) & 0xFFFFFFFF; $s13 ^= $s1; $s13 = (($s13 >> 16) | ($s13 << 16)) & 0xFFFFFFFF;
            $s9 = ($s9 + $s13) & 0xFFFFFFFF; $s5 ^= $s9; $s5 = (($s5 >> 12) | ($s5 << 20)) & 0xFFFFFFFF;
            $s1 = ($s1 + $s5 + $m[$o[3]]) & 0xFFFFFFFF; $s13 ^= $s1; $s13 = (($s13 >> 8) | ($s13 << 24)) & 0xFFFFFFFF;
            $s9 = ($s9 + $s13) & 0xFFFFFFFF; $s5 ^= $s9; $s5 = (($s5 >> 7) | ($s5 << 25)) & 0xFFFFFFFF;

            $s2 = ($s2 + $s6 + $m[$o[4]]) & 0xFFFFFFFF; $s14 ^= $s2; $s14 = (($s14 >> 16) | ($s14 << 16)) & 0xFFFFFFFF;
            $s10 = ($s10 + $s14) & 0xFFFFFFFF; $s6 ^= $s10; $s6 = (($s6 >> 12) | ($s6 << 20)) & 0xFFFFFFFF;
            $s2 = ($s2 + $s6 + $m[$o[5]]) & 0xFFFFFFFF; $s14 ^= $s2; $s14 = (($s14 >> 8) | ($s14 << 24)) & 0xFFFFFFFF;
            $s10 = ($s10 + $s14) & 0xFFFFFFFF; $s6 ^= $s10; $s6 = (($s6 >> 7) | ($s6 << 25)) & 0xFFFFFFFF;

            $s3 = ($s3 + $s7 + $m[$o[6]]) & 0xFFFFFFFF; $s15 ^= $s3; $s15 = (($s15 >> 16) | ($s15 << 16)) & 0xFFFFFFFF;
            $s11 = ($s11 + $s15) & 0xFFFFFFFF; $s7 ^= $s11; $s7 = (($s7 >> 12) | ($s7 << 20)) & 0xFFFFFFFF;
            $s3 = ($s3 + $s7 + $m[$o[7]]) & 0xFFFFFFFF; $s15 ^= $s3; $s15 = (($s15 >> 8) | ($s15 << 24)) & 0xFFFFFFFF;
            $s11 = ($s11 + $s15) & 0xFFFFFFFF; $s7 ^= $s11; $s7 = (($s7 >> 7) | ($s7 << 25)) & 0xFFFFFFFF;

            // diagonals
            $s0 = ($s0 + $s5 + $m[$o[8]]) & 0xFFFFFFFF; $s15 ^= $s0; $s15 = (($s15 >> 16) | ($s15 << 16)) & 0xFFFFFFFF;
            $s10 = ($s10 + $s15) & 0xFFFFFFFF; $s5 ^= $s10; $s5 = (($s5 >> 12) | ($s5 << 20)) & 0xFFFFFFFF;
            $s0 = ($s0 + $s5 + $m[$o[9]]) & 0xFFFFFFFF; $s15 ^= $s0; $s15 = (($s15 >> 8) | ($s15 << 24)) & 0xFFFFFFFF;
            $s10 = ($s10 + $s15) & 0xFFFFFFFF; $s5 ^= $s10; $s5 = (($s5 >> 7) | ($s5 << 25)) & 0xFFFFFFFF;

            $s1 = ($s1 + $s6 + $m[$o[10]]) & 0xFFFFFFFF; $s12 ^= $s1; $s12 = (($s12 >> 16) | ($s12 << 16)) & 0xFFFFFFFF;
            $s11 = ($s11 + $s12) & 0xFFFFFFFF; $s6 ^= $s11; $s6 = (($s6 >> 12) | ($s6 << 20)) & 0xFFFFFFFF;
            $s1 = ($s1 + $s6 + $m[$o[11]]) & 0xFFFFFFFF; $s12 ^= $s1; $s12 = (($s12 >> 8) | ($s12 << 24)) & 0xFFFFFFFF;
            $s11 = ($s11 + $s12) & 0xFFFFFFFF; $s6 ^= $s11; $s6 = (($s6 >> 7) | ($s6 << 25)) & 0xFFFFFFFF;

            $s2 = ($s2 + $s7 + $m[$o[12]]) & 0xFFFFFFFF; $s13 ^= $s2; $s13 = (($s13 >> 16) | ($s13 << 16)) & 0xFFFFFFFF;
            $s8 = ($s8 + $s13) & 0xFFFFFFFF; $s7 ^= $s8; $s7 = (($s7 >> 12) | ($s7 << 20)) & 0xFFFFFFFF;
            $s2 = ($s2 + $s7 + $m[$o[13]]) & 0xFFFFFFFF; $s13 ^= $s2; $s13 = (($s13 >> 8) | ($s13 << 24)) & 0xFFFFFFFF;
            $s8 = ($s8 + $s13) & 0xFFFFFFFF; $s7 ^= $s8; $s7 = (($s7 >> 7) | ($s7 << 25)) & 0xFFFFFFFF;

            $s3 = ($s3 + $s4 + $m[$o[14]]) & 0xFFFFFFFF; $s14 ^= $s3; $s14 = (($s14 >> 16) | ($s14 << 16)) & 0xFFFFFFFF;
            $s9 = ($s9 + $s14) & 0xFFFFFFFF; $s4 ^= $s9; $s4 = (($s4 >> 12) | ($s4 << 20)) & 0xFFFFFFFF;
            $s3 = ($s3 + $s4 + $m[$o[15]]) & 0xFFFFFFFF; $s14 ^= $s3; $s14 = (($s14 >> 8) | ($s14 << 24)) & 0xFFFFFFFF;
            $s9 = ($s9 + $s14) & 0xFFFFFFFF; $s4 ^= $s9; $s4 = (($s4 >> 7) | ($s4 << 25)) & 0xFFFFFFFF;
        }
        return [
            $s0 ^ $s8, $s1 ^ $s9, $s2 ^ $s10, $s3 ^ $s11, $s4 ^ $s12, $s5 ^ $s13, $s6 ^ $s14, $s7 ^ $s15,
            $s8 ^ $cv[0], $s9 ^ $cv[1], $s10 ^ $cv[2], $s11 ^ $cv[3], $s12 ^ $cv[4], $s13 ^ $cv[5], $s14 ^ $cv[6], $s15 ^ $cv[7],
        ];
    }

    /** @return list<list<int>> */
    private static function schedule(): array
    {
        $perm = [2, 6, 3, 10, 7, 0, 4, 13, 1, 11, 12, 5, 9, 14, 15, 8];
        $order = range(0, 15);
        $out = [];
        for ($r = 0; $r < 7; $r++) {
            $out[] = $order;
            $order = array_map(static fn (int $i): int => $order[$i], $perm);
        }
        return $out;
    }
}
