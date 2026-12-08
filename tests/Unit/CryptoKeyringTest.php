<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Crypto;
use App\Core\Hasher;
use App\Services\BackupService;
use PHPUnit\Framework\TestCase;

/**
 * FR12 / POTVMS.md §5.15 "Encryption key backup and rotation procedure" (open item "a tool to
 * rotate encryption keys"), TC24 kept: the Crypto keyring behind bin/rotate-keys.php.
 * New values are "v2:<kid>:..." and round-trip; legacy "v1:" values still decrypt with the
 * current or any previous key; a value is decrypted by the key its kid names; an unknown kid
 * is rejected; the kid itself is authenticated. Also the pepper id and the backup key
 * fingerprint that old manifests use.
 */
final class CryptoKeyringTest extends TestCase
{
    /**
     * A raw 32-byte test key made of one repeated byte.
     */
    private static function key(int $byte): string
    {
        return str_repeat(chr($byte), 32);
    }

    /**
     * A value in the pre-keyring format, exactly as the old Crypto::encrypt() wrote it.
     */
    private static function legacyV1(string $key, string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = (string) openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function testNewValuesAreV2WithTheKeyIdAndRoundTrip(): void
    {
        $crypto = new Crypto(self::key(0x0a));
        $kid = substr(hash('sha256', self::key(0x0a)), 0, 8);

        $this->assertSame($kid, $crypto->keyId());
        $this->assertSame($kid, Crypto::keyIdFor(self::key(0x0a)));
        $this->assertSame('v2:' . $kid . ':', $crypto->currentPrefix());
        foreach (['63-123456 A 42', '', 'ünïcödé ✓', str_repeat('x', 5000)] as $value) {
            $payload = $crypto->encrypt($value);
            $this->assertStringStartsWith('v2:' . $kid . ':', $payload);
            $this->assertTrue($crypto->isCurrent($payload));
            $this->assertSame($value, $crypto->decrypt($payload));
        }
        $this->assertNotSame($crypto->encrypt('same'), $crypto->encrypt('same'), 'TC24: a random IV makes every ciphertext unique.');
    }

    public function testLegacyV1ValuesDecryptWithTheCurrentKey(): void
    {
        $crypto = new Crypto(self::key(0x0a));
        $legacy = self::legacyV1(self::key(0x0a), 'Tendai Moyo');

        $this->assertSame('Tendai Moyo', $crypto->decrypt($legacy));
        $this->assertFalse($crypto->isCurrent($legacy), 'A v1 value is re-encrypted by a rotation.');
    }

    public function testLegacyV1ValuesDecryptWithAPreviousKey(): void
    {
        $legacy = self::legacyV1(self::key(0x0a), '12 Samora Machel Ave');

        $this->assertSame('12 Samora Machel Ave', (new Crypto(self::key(0x0b), [self::key(0x0c), self::key(0x0a)]))->decrypt($legacy));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('wrong key or tampered data');
        (new Crypto(self::key(0x0b), [self::key(0x0c)]))->decrypt($legacy);
    }

    public function testV2ValuesDecryptWithThePreviousKeyTheirKidNames(): void
    {
        $old = new Crypto(self::key(0x0a));
        $payload = $old->encrypt('45-678901 D 23');
        $rotated = new Crypto(self::key(0x0b), [self::key(0x0a)]);

        $this->assertSame('45-678901 D 23', $rotated->decrypt($payload));
        $this->assertSame([Crypto::keyIdFor(self::key(0x0b)), Crypto::keyIdFor(self::key(0x0a))], $rotated->keyIds());
        $this->assertStringStartsWith($rotated->currentPrefix(), $rotated->encrypt('x'), 'New values use the current key only.');
        $this->assertSame('v2:' . Crypto::keyIdFor(self::key(0x0b)) . ':', $rotated->currentPrefix());
        $this->assertFalse($rotated->isCurrent($payload));
    }

    public function testAnUnknownKeyIdIsRejected(): void
    {
        $payload = (new Crypto(self::key(0x0a)))->encrypt('secret');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown encryption key id ' . Crypto::keyIdFor(self::key(0x0a)));
        (new Crypto(self::key(0x0b), [self::key(0x0c)]))->decrypt($payload);
    }

    public function testTheKeyIdIsAuthenticated(): void
    {
        $keyring = new Crypto(self::key(0x0a), [self::key(0x0b)]);
        $payload = $keyring->encrypt('secret');
        $swapped = str_replace(Crypto::keyIdFor(self::key(0x0a)), Crypto::keyIdFor(self::key(0x0b)), $payload);

        $this->expectException(\RuntimeException::class);
        $keyring->decrypt($swapped);
    }

    public function testMalformedPayloadsAreRejected(): void
    {
        $crypto = new Crypto(self::key(0x0a));
        foreach (['', 'plain text', 'v2:', 'v2:ZZZZZZZZ:abcd', 'v2:' . $crypto->keyId() . ':***', 'v3:abc', 'v1:' . base64_encode('short')] as $bad) {
            try {
                $crypto->decrypt($bad);
                $this->fail('Accepted a malformed payload: ' . $bad);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFromConfigBuildsTheKeyringFromAppKeyAndPreviousKeys(): void
    {
        $current = 'base64:' . base64_encode(self::key(0x0b));
        $previous = ['base64:' . base64_encode(self::key(0x0a)), 'base64:' . base64_encode(self::key(0x0b))];
        $keyring = Crypto::fromConfig($current, $previous);

        $this->assertSame(Crypto::keyIdFor(self::key(0x0b)), $keyring->keyId());
        $this->assertSame([Crypto::keyIdFor(self::key(0x0b)), Crypto::keyIdFor(self::key(0x0a))], $keyring->keyIds(), 'Duplicates are dropped.');
        $this->assertSame('x', $keyring->decrypt((new Crypto(self::key(0x0a)))->encrypt('x')));
        $this->assertSame(self::key(0x0a), Crypto::decodeConfigKey($previous[0]));
    }

    public function testInvalidPreviousKeysAreRejected(): void
    {
        foreach ([['not-base64-prefixed'], ['base64:' . base64_encode('too-short')], [42]] as $previous) {
            try {
                Crypto::fromConfig('base64:' . base64_encode(self::key(0x0a)), $previous);
                $this->fail('Accepted an invalid previous key.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new Crypto(self::key(0x0a), ['short']);
    }

    public function testGeneratedKeysAreValidAndDistinct(): void
    {
        $a = Crypto::generateConfigKey();
        $b = Crypto::generateConfigKey();

        $this->assertNotSame($a, $b);
        $this->assertSame(32, strlen(Crypto::decodeConfigKey($a)));
        $this->assertSame('y', Crypto::fromConfig($a)->decrypt(Crypto::fromConfig($a)->encrypt('y')));
    }

    public function testPepperIdNamesThePepperWithoutRevealingIt(): void
    {
        $pepper = Hasher::generatePepper();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $pepper);
        $hasher = new Hasher($pepper);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $hasher->pepperId());
        $this->assertSame($hasher->pepperId(), (new Hasher($pepper))->pepperId());
        $this->assertNotSame($hasher->pepperId(), (new Hasher(Hasher::generatePepper()))->pepperId());
    }

    public function testBackupKeyFingerprintIsUnchangedSoOldManifestsStillMatch(): void
    {
        $configKey = 'base64:' . base64_encode(self::key(0x0a));

        // The formula every manifest written before the keyring used.
        $this->assertSame(substr(hash('sha256', 'potvms-backup-key-id|' . $configKey), 0, 16), BackupService::keyFingerprint($configKey));
        $this->assertNotSame(BackupService::keyFingerprint($configKey), BackupService::keyFingerprint('base64:' . base64_encode(self::key(0x0b))));
    }
}
