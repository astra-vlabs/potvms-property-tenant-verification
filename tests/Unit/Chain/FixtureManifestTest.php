<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * The cross-language fixtures are exactly what tests/js/generate-fixtures.mjs wrote: every file under
 * tests/fixtures/canonical and tests/fixtures/merkle is listed in tests/fixtures/manifest.json with the
 * sha256 of its text and the length of each top-level array. Without this, deleting one case left
 * PHPUnit green (review finding 4); only the JS suite noticed, through the generator's --check.
 * tests/js/fixtures.test.mjs asserts the same manifest.
 */
final class FixtureManifestTest extends TestCase
{
    public function testEveryFixtureFileIsListedAndNothingElse(): void
    {
        $onDisk = [];
        foreach (['canonical', 'merkle'] as $dir) {
            foreach (glob(ChainFixtures::path($dir . '/*.json')) ?: [] as $path) {
                $onDisk[] = $dir . '/' . basename($path);
            }
        }
        sort($onDisk);
        $listed = array_keys(get_object_vars(ChainFixtures::load('manifest.json')->files));
        sort($listed);

        $this->assertSame($listed, $onDisk);
        $this->assertGreaterThanOrEqual(18, count($listed));
    }

    /**
     * @return array<string, array{0: string, 1: \stdClass}>
     */
    public static function manifestEntries(): array
    {
        $out = [];
        foreach (get_object_vars(ChainFixtures::load('manifest.json')->files) as $file => $entry) {
            $out[(string) $file] = [(string) $file, $entry];
        }

        return $out;
    }

    #[DataProvider('manifestEntries')]
    public function testFileMatchesTheManifest(string $file, \stdClass $entry): void
    {
        $text = file_get_contents(ChainFixtures::path($file));
        $this->assertIsString($text);
        // A checkout with CRLF line endings holds the same fixture (.gitattributes asks for LF).
        $this->assertSame($entry->sha256, hash('sha256', str_replace("\r\n", "\n", $text)), $file . ' is unchanged since it was generated');

        $counts = [];
        foreach (get_object_vars(ChainFixtures::load($file)) as $key => $value) {
            if (is_array($value)) {
                $counts[$key] = count($value);
            }
        }
        $this->assertSame(get_object_vars($entry->counts), $counts, $file . ' has every case');
    }
}
