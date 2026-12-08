<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Keccak;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * Pure-PHP Keccak-256 (CHAIN-ARCHITECTURE.md §3): the original Keccak with 0x01 padding, which is what
 * Solidity's keccak256 and every Ethereum library compute. Checked against the published vectors,
 * the rate boundary (136 bytes), multi-byte UTF-8, a 1 MiB input and 200 random inputs hashed by
 * js-sha3 (tests/fixtures/canonical/keccak*.json, shared with the JS suite).
 */
final class KeccakTest extends TestCase
{
    public function testArchitectureVectors(): void
    {
        $this->assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak::hash(''));
        $this->assertSame('4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45', Keccak::hash('abc'));
    }

    public function testIsKeccakNotNistSha3(): void
    {
        $this->assertNotSame(hash('sha3-256', ''), Keccak::hash(''));
        $this->assertNotSame(hash('sha3-256', 'abc'), Keccak::hash('abc'));
    }

    public function testRawOutputIsTheThirtyTwoBytes(): void
    {
        $raw = Keccak::hash('abc', true);
        $this->assertSame(32, strlen($raw));
        $this->assertSame(Keccak::hash('abc'), bin2hex($raw));
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function vectors(): array
    {
        return ChainFixtures::cases('canonical/keccak.json', 'vectors');
    }

    #[DataProvider('vectors')]
    public function testFixtureVector(\stdClass $case): void
    {
        $bytes = isset($case->input_utf8) ? (string) $case->input_utf8 : (string) hex2bin((string) $case->input_hex);
        $this->assertSame($case->length, strlen($bytes));
        $this->assertSame($case->keccak256, '0x' . Keccak::hash($bytes));
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function generatedInputs(): array
    {
        return ChainFixtures::cases('canonical/keccak.json', 'generated');
    }

    #[DataProvider('generatedInputs')]
    public function testLargeGeneratedInput(\stdClass $case): void
    {
        $this->assertSame($case->keccak256, '0x' . Keccak::hash(ChainFixtures::generate($case->generate)));
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function randomInputs(): array
    {
        $out = [];
        foreach (ChainFixtures::load('canonical/keccak-random.json')->cases as $i => $case) {
            $out['random #' . $i . ' (' . $case->length . ' bytes)'] = [$case];
        }

        return $out;
    }

    #[DataProvider('randomInputs')]
    public function testRandomInputMatchesJsSha3(\stdClass $case): void
    {
        $this->assertSame($case->keccak256, '0x' . Keccak::hash((string) hex2bin((string) $case->input_hex)));
    }

    public function testRandomCrossCheckHasTwoHundredCases(): void
    {
        $this->assertCount(200, ChainFixtures::load('canonical/keccak-random.json')->cases);
    }

    /**
     * The vectors must include the lengths around the rate (136 bytes) and twice the rate, where the
     * 0x01 padding byte and the final 0x80 bit share one byte (length 135) or spill into an extra block.
     */
    public function testFixturesCoverTheRateBoundaries(): void
    {
        $lengths = [];
        foreach (ChainFixtures::load('canonical/keccak.json')->vectors as $case) {
            $lengths[] = $case->length;
        }
        foreach ([0, 135, 136, 137, 271, 272, 273] as $length) {
            $this->assertContains($length, $lengths, 'fixture has a ' . $length . '-byte vector');
        }
    }

    public function testHashesARecordSizedInputWellUnderFiveMilliseconds(): void
    {
        $input = ChainFixtures::generate((object) ['pattern' => 'mod251', 'length' => 2048]);
        Keccak::hash($input);
        $times = [];
        for ($i = 0; $i < 25; $i++) {
            $start = hrtime(true);
            Keccak::hash($input);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        $median = $times[intdiv(count($times), 2)];
        $this->assertLessThan(5.0, $median, sprintf('median %.3f ms for 2 KiB', $median));
    }
}
