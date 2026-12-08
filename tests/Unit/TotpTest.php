<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Totp;
use PHPUnit\Framework\TestCase;

/**
 * §5.1 MFA (phase 2): TOTP against the published test vectors — RFC 4648 §10 (base32),
 * RFC 4226 Appendix D (HOTP) and RFC 6238 Appendix B (TOTP, SHA1, 8 digits) — plus the
 * drift window and replay protection used at sign-in.
 */
final class TotpTest extends TestCase
{
    /** RFC 6238 Appendix B / RFC 4226 Appendix D shared secret (ASCII "12345678901234567890"). */
    private const RFC_KEY = '12345678901234567890';

    public function testBase32MatchesRfc4648Vectors(): void
    {
        $vectors = [
            '' => '',
            'f' => 'MY======',
            'fo' => 'MZXQ====',
            'foo' => 'MZXW6===',
            'foob' => 'MZXW6YQ=',
            'fooba' => 'MZXW6YTB',
            'foobar' => 'MZXW6YTBOI======',
        ];
        foreach ($vectors as $plain => $encoded) {
            $this->assertSame($encoded, Totp::base32Encode((string) $plain, true), "encode '{$plain}'");
            $this->assertSame((string) $plain, Totp::base32Decode($encoded), "decode '{$encoded}'");
        }
        $this->assertSame('MZXW6YTBOI', Totp::base32Encode('foobar'));
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::base32Encode(self::RFC_KEY));
    }

    public function testBase32DecodeIsLenientAboutCaseSpacingAndPaddingButRejectsBadCharacters(): void
    {
        $this->assertSame(self::RFC_KEY, Totp::base32Decode('gezd gnbv gy3t qojq-gezd gnbv gy3t qojq'));
        $this->assertSame('foobar', Totp::base32Decode('mzxw6ytboi'));
        $this->expectException(\InvalidArgumentException::class);
        Totp::base32Decode('ABC1');
    }

    public function testHotpMatchesRfc4226AppendixD(): void
    {
        $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];
        foreach ($expected as $counter => $code) {
            $this->assertSame($code, Totp::hotp(self::RFC_KEY, $counter), "counter {$counter}");
        }
    }

    public function testTotpMatchesRfc6238AppendixBSha1Vectors(): void
    {
        $secret = Totp::base32Encode(self::RFC_KEY);
        $vectors = [
            59 => '94287082',
            1111111109 => '07081804',
            1111111111 => '14050471',
            1234567890 => '89005924',
            2000000000 => '69279037',
            20000000000 => '65353130',
        ];
        foreach ($vectors as $time => $code) {
            $this->assertSame($code, Totp::at($secret, $time, 8), "T = {$time}");
            $this->assertSame(Totp::timeStep($time), Totp::verify($secret, $code, null, 0, $time, 8), "verify T = {$time}");
        }
    }

    public function testGeneratedSecretsAre160BitBase32(): void
    {
        $secret = Totp::generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
        $this->assertNotSame($secret, Totp::generateSecret());
    }

    public function testVerifyAcceptsOneStepOfDriftEitherWayButNoMore(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_015;
        $step = Totp::timeStep($now);
        $this->assertSame($step, Totp::verify($secret, Totp::at($secret, $now), null, 1, $now));
        $this->assertSame($step - 1, Totp::verify($secret, Totp::at($secret, $now - 30), null, 1, $now));
        $this->assertSame($step + 1, Totp::verify($secret, Totp::at($secret, $now + 30), null, 1, $now));
        $this->assertNull(Totp::verify($secret, Totp::at($secret, $now - 60), null, 1, $now));
        $this->assertNull(Totp::verify($secret, Totp::at($secret, $now + 60), null, 1, $now));
    }

    public function testVerifyRejectsReplayedAndOlderSteps(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_015;
        $step = Totp::timeStep($now);
        $code = Totp::at($secret, $now);

        $this->assertSame($step, Totp::verify($secret, $code, $step - 1, 1, $now));
        $this->assertNull(Totp::verify($secret, $code, $step, 1, $now), 'the same step is never accepted twice');
        $this->assertNull(Totp::verify($secret, Totp::at($secret, $now - 30), $step, 1, $now), 'an older step is refused');
        $this->assertSame($step + 1, Totp::verify($secret, Totp::at($secret, $now + 30), $step, 1, $now));
    }

    public function testVerifyRejectsMalformedCodes(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_015;
        $code = Totp::at($secret, $now);
        foreach (['', '12345', '1234567', 'abcdef', ' ' . $code, $code . "\n", '12 345'] as $bad) {
            $this->assertNull(Totp::verify($secret, $bad, null, 1, $now), var_export($bad, true));
        }
        $this->assertNull(Totp::verify('', $code, null, 1, $now));
    }

    public function testProvisioningUriFollowsTheKeyUriFormat(): void
    {
        $uri = Totp::provisioningUri('POTVMS', 'admin@potvms.test', 'GEZDGNBVGY3TQOJQ');
        $this->assertSame(
            'otpauth://totp/POTVMS:admin%40potvms.test?secret=GEZDGNBVGY3TQOJQ&issuer=POTVMS&algorithm=SHA1&digits=6&period=30',
            $uri,
        );
    }
}
