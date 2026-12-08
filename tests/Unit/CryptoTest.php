<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Crypto;
use PHPUnit\Framework\TestCase;

/**
 * TC24 — Encryption round-trip: a value encrypts, decrypts identically, and produces a
 * different ciphertext each time (random IV). Tampering and wrong keys are rejected.
 * The keyring format (v2, key ids, previous keys) is covered by CryptoKeyringTest.
 */
final class CryptoTest extends TestCase
{
    private function crypto(?string $key = null): Crypto
    {
        return new Crypto($key ?? str_repeat("\x01", 32));
    }

    public function testRoundTripReturnsTheOriginalValue(): void
    {
        $crypto = $this->crypto();
        foreach (['63-123456 A 42', 'Tendai Moyo', '12 Samora Machel Ave, Harare', '', 'ünïcödé ✓'] as $value) {
            $this->assertSame($value, $crypto->decrypt($crypto->encrypt($value)));
        }
    }

    public function testSameValueEncryptsDifferentlyEachTime(): void
    {
        $crypto = $this->crypto();
        $a = $crypto->encrypt('63-123456 A 42');
        $b = $crypto->encrypt('63-123456 A 42');
        $this->assertNotSame($a, $b, 'A random IV must make every ciphertext unique.');
        $this->assertStringNotContainsString('63-123456', $a);
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $crypto = $this->crypto();
        $payload = $crypto->encrypt('secret');
        $header = substr($payload, 0, (int) strrpos($payload, ':') + 1);
        $raw = base64_decode(substr($payload, strlen($header)), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);
        $this->expectException(\RuntimeException::class);
        $crypto->decrypt($header . base64_encode($raw));
    }

    public function testWrongKeyCannotDecrypt(): void
    {
        $payload = $this->crypto()->encrypt('secret');
        $this->expectException(\RuntimeException::class);
        $this->crypto(str_repeat("\x02", 32))->decrypt($payload);
    }

    public function testKeyMustBe32Bytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Crypto('too-short');
    }

    public function testConfigKeyFormat(): void
    {
        $crypto = Crypto::fromConfigKey('base64:' . base64_encode(str_repeat("\x03", 32)));
        $this->assertSame('x', $crypto->decrypt($crypto->encrypt('x')));
    }

    public function testNullablePassThrough(): void
    {
        $crypto = $this->crypto();
        $this->assertNull($crypto->encryptNullable(null));
        $this->assertNull($crypto->decryptNullable(null));
    }
}
