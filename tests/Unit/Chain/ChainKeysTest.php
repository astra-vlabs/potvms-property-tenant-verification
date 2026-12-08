<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Keccak;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\ChainKeys;
use App\Services\PropertyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * Stable on-chain keys (CHAIN-ARCHITECTURE.md §2 C1, C2, C4, C5) and the on-chain time and scope
 * conversions (§4, §5.6). tests/fixtures/canonical/keys.json is shared with tests/js/keys.test.mjs.
 *
 * TC31 groundwork: the certificate key is computable from the QR token alone, identically in PHP and
 * in the browser, so a verifier can eth_call verify(key) without trusting the site.
 */
final class ChainKeysTest extends TestCase
{
    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function keyCases(): array
    {
        return ChainFixtures::cases('canonical/keys.json');
    }

    #[DataProvider('keyCases')]
    public function testFixture(\stdClass $case): void
    {
        $call = [ChainKeys::class, (string) $case->fn];
        $this->assertTrue(is_callable($call), 'ChainKeys::' . $case->fn . ' exists');
        if (($case->only ?? 'php') !== 'php') {
            $this->assertSame('js', $case->only);

            return;
        }
        $args = ChainFixtures::input($case->args);

        if (isset($case->error)) {
            try {
                $call(...$args);
                $this->fail('Expected rejection: ' . $case->error);
            } catch (ChainEncodingException $e) {
                $this->assertSame($case->error, $e->reason, $e->getMessage());
            }

            return;
        }

        $this->assertSame(ChainFixtures::toArray($case->expected), $call(...$args));
        if (isset($case->preimage)) {
            $this->assertSame($case->expected, '0x' . Keccak::hash((string) $case->preimage));
        }
    }

    public function testKeysAreBytes32LowercaseHex(): void
    {
        $id = '3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34';
        foreach ([ChainKeys::propertyKey($id), ChainKeys::spaceKey($id, null), ChainKeys::certificateKey('abc_DEF-123')] as $key) {
            $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', $key);
        }
        $this->assertNotSame(ChainKeys::propertyKey($id), ChainKeys::tenancyKey($id), 'the type is part of the key');
        $this->assertNotSame(ChainKeys::spaceKey($id, null), ChainKeys::propertyKey($id));
    }

    /**
     * Review findings 3 and 6: hashText refuses bytes that are not UTF-8 (as its JS twin), and ids must
     * be lowercase (MySQL matches CHAR(36) ids case-insensitively, keys must not silently differ).
     */
    public function testHashTextAndIdsAreStrict(): void
    {
        $this->assertSame('0x' . Keccak::hash('potvms:x'), ChainKeys::hashText('potvms:x'));
        foreach (["\xED\xA0\x80", "\xFF", "a\xC0\xAFb", "\xF4\x90\x80\x80"] as $bytes) {
            try {
                ChainKeys::hashText($bytes);
                $this->fail('Expected rejection of ' . bin2hex($bytes));
            } catch (ChainEncodingException $e) {
                $this->assertSame('utf8', $e->reason);
            }
        }
        $this->assertTrue(ChainKeys::isUuid('3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34'));
        $this->assertFalse(ChainKeys::isUuid('3F0C2D9E-8A41-4B7E-9D15-6C2F0E7A1B34'));
        $this->assertFalse(ChainKeys::isUuid('3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1B34'));
    }

    public function testCertificateKeyUsesTheTokenExactlyAsIssued(): void
    {
        $this->assertNotSame(ChainKeys::certificateKey('AbC'), ChainKeys::certificateKey('ABC'), 'base64url is case-sensitive');
        $this->assertSame('0x' . Keccak::hash('potvms:certificate:AbC-_9'), ChainKeys::certificateKey('AbC-_9'));
    }

    /**
     * The anchor is computed from the stored stand_number, which PropertyService already normalised
     * (mb_strtoupper, \s collapsed). ChainKeys::normaliseStand must leave every such value unchanged,
     * so the on-chain stand hash is simply keccak256("potvms:stand:" ‖ stored value).
     */
    public function testStandNormalisationIsIdempotentOnStoredStandNumbers(): void
    {
        $typed = [
            '  stand 4521   avondale ',
            "stand\u{00A0}889\tbelvedere",
            "Stand 12\u{2003}Hillside\u{0085}Bulawayo",
            "stand 7 ñandú ß\u{180E}x",
            "a\u{FEFF}b\u{200B}c",
            'STAND 77 MABELREIGN',
        ];
        foreach ($typed as $input) {
            $stored = PropertyService::normaliseStandNumber($input);
            $this->assertSame($stored, ChainKeys::normaliseStand($stored), json_encode($input, JSON_THROW_ON_ERROR));
        }
    }

    public function testDateConversionRoundTrips(): void
    {
        foreach (['1970-01-02', '2000-02-29', '2025-12-31', '2026-01-01', '2026-09-26', '2100-03-01', '9999-12-31'] as $date) {
            $this->assertSame($date, ChainKeys::chainToDate(ChainKeys::dateToChain($date)));
        }
        foreach (['2026-09-26 00:00:00', '2026-09-26 01:59:59', '2026-12-31 23:59:59', '2038-01-19 05:14:08'] as $datetime) {
            $this->assertSame($datetime, ChainKeys::chainToDatetime(ChainKeys::datetimeToChain($datetime)));
        }
    }

    /**
     * The fixed UTC+2 offset agrees with PHP's own Africa/Harare zone for any modern date (the zone
     * has had no DST and no offset change since 1903).
     */
    public function testFixedOffsetAgreesWithTheAfricaHarareZone(): void
    {
        $zone = new \DateTimeZone('Africa/Harare');
        foreach (['2026-09-26 14:30:05', '1999-12-31 23:59:59', '2026-06-21 00:00:00', '2075-01-01 12:00:00'] as $datetime) {
            $expected = (new \DateTimeImmutable($datetime, $zone))->getTimestamp();
            $this->assertSame($expected, ChainKeys::datetimeToChain($datetime));
        }
        $this->assertSame((new \DateTimeImmutable('2026-09-26 00:00:00', $zone))->getTimestamp(), ChainKeys::dateToChain('2026-09-26'));
    }

    public function testScopeMaskRoundTrips(): void
    {
        for ($mask = 0; $mask <= 7; $mask++) {
            $this->assertSame($mask, ChainKeys::scopeMask(ChainKeys::scopeFromMask($mask)));
        }
        $this->assertSame(0, ChainKeys::scopeMask([]));
        $this->assertSame(0, ChainKeys::scopeMask(''));
    }

    public function testRejectionReasonIsExposed(): void
    {
        try {
            ChainKeys::dateToChain('26-09-2026');
            $this->fail('Expected rejection');
        } catch (ChainEncodingException $e) {
            $this->assertSame('date', $e->reason);
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
        }
    }
}
