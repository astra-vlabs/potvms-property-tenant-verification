<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Hasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TC25 — HMAC lookup: the same national ID entered with different spacing, separators or
 * case resolves to the same hash.
 */
final class HasherTest extends TestCase
{
    private function hasher(string $pepper = 'pepper-pepper-pepper-pepper-pepper-32'): Hasher
    {
        return new Hasher($pepper);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nationalIdVariants(): array
    {
        return [
            'canonical' => ['63-123456 A 42'],
            'lowercase' => ['63-123456 a 42'],
            'no separators' => ['63123456A42'],
            'extra spaces' => ['  63 - 123456  A  42 '],
            'slashes' => ['63/123456/A/42'],
            'tabs' => ["63\t123456\tA\t42"],
        ];
    }

    #[DataProvider('nationalIdVariants')]
    public function testNationalIdVariantsHashIdentically(string $variant): void
    {
        $hasher = $this->hasher();
        $this->assertSame(
            $hasher->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID),
            $hasher->lookup($variant, Hasher::KIND_NATIONAL_ID),
        );
    }

    public function testDifferentIdsHashDifferently(): void
    {
        $hasher = $this->hasher();
        $this->assertNotSame(
            $hasher->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID),
            $hasher->lookup('63-123457 A 42', Hasher::KIND_NATIONAL_ID),
        );
    }

    public function testKindIsPartOfTheKey(): void
    {
        $hasher = $this->hasher();
        $this->assertNotSame(
            $hasher->lookup('ABC123', Hasher::KIND_NATIONAL_ID),
            $hasher->lookup('ABC123', Hasher::KIND_PASSPORT),
        );
    }

    public function testPepperChangesTheHash(): void
    {
        $this->assertNotSame(
            $this->hasher()->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID),
            $this->hasher('another-pepper-another-pepper-12345')->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID),
        );
    }

    public function testHashIsHexSha256(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->hasher()->lookup('x', Hasher::KIND_GENERIC));
    }

    public function testIdentifierNormalisationLowercasesAndStripsSpaces(): void
    {
        $this->assertSame('tendai@potvms.test', Hasher::normalise(' Tendai@POTVMS.test ', Hasher::KIND_IDENTIFIER));
    }

    public function testDigestIsStableRegardlessOfKeyOrder(): void
    {
        $hasher = $this->hasher();
        $this->assertSame($hasher->digest(['a' => 1, 'b' => 2]), $hasher->digest(['b' => 2, 'a' => 1]));
    }

    public function testShortPepperIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Hasher('short');
    }

    public function testRandomCodeUsesUnambiguousAlphabet(): void
    {
        $code = Hasher::randomCode(200);
        $this->assertSame(200, strlen($code));
        $this->assertDoesNotMatchRegularExpression('/[01IO]/', $code);
    }
}
