<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Keccak-256, the hash Ethereum and Solidity call keccak256 (CHAIN-ARCHITECTURE.md §3).
 *
 * This is the ORIGINAL Keccak submission with multi-rate padding 0x01 … 0x80, not NIST SHA3-256
 * (padding 0x06), so hash('sha3-256', …) gives a different result and must never be used for chain
 * commitments. PHP has no native keccak256 and this build has no GMP, so this is a pure-PHP
 * Keccak-f[1600] over native 64-bit integers (PHP_INT_SIZE 8): rotations mask off the sign bits that
 * PHP's arithmetic right shift drags in, and the round body is fully unrolled for speed (a 2 KiB
 * record hashes in about a millisecond).
 *
 *   Keccak::hash('abc')        // "4e03657a…6c45" (64 lowercase hex characters, like hash())
 *   Keccak::hash('abc', true)  // the 32 raw bytes
 *   '0x' . Keccak::hash($s)    // the bytes32 form used everywhere on chain
 *
 * Input is a byte string: UTF-8 text is hashed as its UTF-8 bytes, exactly like js-sha3 and ethers.
 * Verified against published vectors, every length around the 136-byte rate, a 1 MiB input and 200
 * random inputs hashed by js-sha3 (tests/Unit/Chain/KeccakTest.php, tests/fixtures/canonical/keccak*.json).
 */
final class Keccak
{
    /** Rate in bytes for a 256-bit output (1600 − 2·256 bits). */
    private const RATE = 136;

    /**
     * Round constants RC[0..23] as signed 64-bit integers (derived from the FIPS 202 LFSR rc(t)).
     */
    private const RC = [
        1, // 0x0000000000000001
        32898, // 0x0000000000008082
        -9223372036854742902, // 0x800000000000808a
        -9223372034707259392, // 0x8000000080008000
        32907, // 0x000000000000808b
        2147483649, // 0x0000000080000001
        -9223372034707259263, // 0x8000000080008081
        -9223372036854743031, // 0x8000000000008009
        138, // 0x000000000000008a
        136, // 0x0000000000000088
        2147516425, // 0x0000000080008009
        2147483658, // 0x000000008000000a
        2147516555, // 0x000000008000808b
        -9223372036854775669, // 0x800000000000008b
        -9223372036854742903, // 0x8000000000008089
        -9223372036854743037, // 0x8000000000008003
        -9223372036854743038, // 0x8000000000008002
        -9223372036854775680, // 0x8000000000000080
        32778, // 0x000000000000800a
        -9223372034707292150, // 0x800000008000000a
        -9223372034707259263, // 0x8000000080008081
        -9223372036854742912, // 0x8000000000008080
        2147483649, // 0x0000000080000001
        -9223372034707259384, // 0x8000000080008008
    ];

    /**
     * Keccak-256 of a byte string.
     *
     * @param string $bytes the message (any bytes; text must already be UTF-8)
     * @param bool $raw true for the 32 raw bytes, false for 64 lowercase hex characters (no 0x)
     */
    public static function hash(string $bytes, bool $raw = false): string
    {
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('Keccak needs 64-bit PHP integers.');
        }

        // Multi-rate padding: 0x01, zeros, then 0x80 on the last byte of the block (0x81 when they coincide).
        $padLength = self::RATE - (strlen($bytes) % self::RATE);
        $message = $bytes . ($padLength === 1 ? "\x81" : "\x01" . str_repeat("\0", $padLength - 2) . "\x80");
        $length = strlen($message);

        $a0 = $a1 = $a2 = $a3 = $a4 = $a5 = $a6 = $a7 = $a8 = $a9 = $a10 = $a11 = $a12 = 0;
        $a13 = $a14 = $a15 = $a16 = $a17 = $a18 = $a19 = $a20 = $a21 = $a22 = $a23 = $a24 = 0;

        for ($offset = 0; $offset < $length; $offset += self::RATE) {
            // Absorb one block: 17 little-endian 64-bit lanes (unpack 'P' yields signed PHP ints).
            $w = unpack('P17', $message, $offset);
            if ($w === false) {
                throw new \RuntimeException('Keccak: cannot read block.');
            }
            $a0 ^= $w[1];
            $a1 ^= $w[2];
            $a2 ^= $w[3];
            $a3 ^= $w[4];
            $a4 ^= $w[5];
            $a5 ^= $w[6];
            $a6 ^= $w[7];
            $a7 ^= $w[8];
            $a8 ^= $w[9];
            $a9 ^= $w[10];
            $a10 ^= $w[11];
            $a11 ^= $w[12];
            $a12 ^= $w[13];
            $a13 ^= $w[14];
            $a14 ^= $w[15];
            $a15 ^= $w[16];
            $a16 ^= $w[17];

            // Keccak-f[1600]: 24 rounds of θ, ρ+π (into $b), χ and ι. Lane (x, y) is $a{x + 5y}.
            for ($round = 0; $round < 24; $round++) {
                $c0 = $a0 ^ $a5 ^ $a10 ^ $a15 ^ $a20;
                $c1 = $a1 ^ $a6 ^ $a11 ^ $a16 ^ $a21;
                $c2 = $a2 ^ $a7 ^ $a12 ^ $a17 ^ $a22;
                $c3 = $a3 ^ $a8 ^ $a13 ^ $a18 ^ $a23;
                $c4 = $a4 ^ $a9 ^ $a14 ^ $a19 ^ $a24;
                $d0 = $c4 ^ (($c1 << 1) | (($c1 >> 63) & 1));
                $d1 = $c0 ^ (($c2 << 1) | (($c2 >> 63) & 1));
                $d2 = $c1 ^ (($c3 << 1) | (($c3 >> 63) & 1));
                $d3 = $c2 ^ (($c4 << 1) | (($c4 >> 63) & 1));
                $d4 = $c3 ^ (($c0 << 1) | (($c0 >> 63) & 1));
                $t = $a0 ^ $d0;
                $b0 = $t;
                $t = $a1 ^ $d1;
                $b10 = ($t << 1) | (($t >> 63) & 0x1);
                $t = $a2 ^ $d2;
                $b20 = ($t << 62) | (($t >> 2) & 0x3FFFFFFFFFFFFFFF);
                $t = $a3 ^ $d3;
                $b5 = ($t << 28) | (($t >> 36) & 0xFFFFFFF);
                $t = $a4 ^ $d4;
                $b15 = ($t << 27) | (($t >> 37) & 0x7FFFFFF);
                $t = $a5 ^ $d0;
                $b16 = ($t << 36) | (($t >> 28) & 0xFFFFFFFFF);
                $t = $a6 ^ $d1;
                $b1 = ($t << 44) | (($t >> 20) & 0xFFFFFFFFFFF);
                $t = $a7 ^ $d2;
                $b11 = ($t << 6) | (($t >> 58) & 0x3F);
                $t = $a8 ^ $d3;
                $b21 = ($t << 55) | (($t >> 9) & 0x7FFFFFFFFFFFFF);
                $t = $a9 ^ $d4;
                $b6 = ($t << 20) | (($t >> 44) & 0xFFFFF);
                $t = $a10 ^ $d0;
                $b7 = ($t << 3) | (($t >> 61) & 0x7);
                $t = $a11 ^ $d1;
                $b17 = ($t << 10) | (($t >> 54) & 0x3FF);
                $t = $a12 ^ $d2;
                $b2 = ($t << 43) | (($t >> 21) & 0x7FFFFFFFFFF);
                $t = $a13 ^ $d3;
                $b12 = ($t << 25) | (($t >> 39) & 0x1FFFFFF);
                $t = $a14 ^ $d4;
                $b22 = ($t << 39) | (($t >> 25) & 0x7FFFFFFFFF);
                $t = $a15 ^ $d0;
                $b23 = ($t << 41) | (($t >> 23) & 0x1FFFFFFFFFF);
                $t = $a16 ^ $d1;
                $b8 = ($t << 45) | (($t >> 19) & 0x1FFFFFFFFFFF);
                $t = $a17 ^ $d2;
                $b18 = ($t << 15) | (($t >> 49) & 0x7FFF);
                $t = $a18 ^ $d3;
                $b3 = ($t << 21) | (($t >> 43) & 0x1FFFFF);
                $t = $a19 ^ $d4;
                $b13 = ($t << 8) | (($t >> 56) & 0xFF);
                $t = $a20 ^ $d0;
                $b14 = ($t << 18) | (($t >> 46) & 0x3FFFF);
                $t = $a21 ^ $d1;
                $b24 = ($t << 2) | (($t >> 62) & 0x3);
                $t = $a22 ^ $d2;
                $b9 = ($t << 61) | (($t >> 3) & 0x1FFFFFFFFFFFFFFF);
                $t = $a23 ^ $d3;
                $b19 = ($t << 56) | (($t >> 8) & 0xFFFFFFFFFFFFFF);
                $t = $a24 ^ $d4;
                $b4 = ($t << 14) | (($t >> 50) & 0x3FFF);
                $a0 = $b0 ^ (~$b1 & $b2);
                $a1 = $b1 ^ (~$b2 & $b3);
                $a2 = $b2 ^ (~$b3 & $b4);
                $a3 = $b3 ^ (~$b4 & $b0);
                $a4 = $b4 ^ (~$b0 & $b1);
                $a5 = $b5 ^ (~$b6 & $b7);
                $a6 = $b6 ^ (~$b7 & $b8);
                $a7 = $b7 ^ (~$b8 & $b9);
                $a8 = $b8 ^ (~$b9 & $b5);
                $a9 = $b9 ^ (~$b5 & $b6);
                $a10 = $b10 ^ (~$b11 & $b12);
                $a11 = $b11 ^ (~$b12 & $b13);
                $a12 = $b12 ^ (~$b13 & $b14);
                $a13 = $b13 ^ (~$b14 & $b10);
                $a14 = $b14 ^ (~$b10 & $b11);
                $a15 = $b15 ^ (~$b16 & $b17);
                $a16 = $b16 ^ (~$b17 & $b18);
                $a17 = $b17 ^ (~$b18 & $b19);
                $a18 = $b18 ^ (~$b19 & $b15);
                $a19 = $b19 ^ (~$b15 & $b16);
                $a20 = $b20 ^ (~$b21 & $b22);
                $a21 = $b21 ^ (~$b22 & $b23);
                $a22 = $b22 ^ (~$b23 & $b24);
                $a23 = $b23 ^ (~$b24 & $b20);
                $a24 = $b24 ^ (~$b20 & $b21);
                $a0 ^= self::RC[$round];
            }
        }

        $digest = pack('P4', $a0, $a1, $a2, $a3);

        return $raw ? $digest : bin2hex($digest);
    }
}
