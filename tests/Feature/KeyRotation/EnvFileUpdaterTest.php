<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\Crypto;
use App\Core\Hasher;
use App\Services\EnvFileUpdater;
use PHPUnit\Framework\TestCase;

/**
 * FR12 / POTVMS.md §5.15 key rotation (open item "a tool to rotate encryption keys"): the
 * env.php rewrite bin/rotate-keys.php performs, on temporary files. The new APP_KEY and
 * HASH_PEPPER replace the old ones, the old APP_KEY is appended to APP_PREVIOUS_KEYS (added
 * when missing), every other entry, comment and line ending is untouched, nothing changes until
 * install() renames the checked copy into place, and an entry that can't be located exactly
 * once is refused without touching the file.
 */
final class EnvFileUpdaterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-env-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
    }

    private function envFile(string $contents, string $name = 'env.php'): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $contents);
        @chmod($path, 0600);

        return $path;
    }

    private static function envSource(string $key, string $pepper, string $previous = "'APP_PREVIOUS_KEYS' => [],     // retired APP_KEYs\n"): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n/*\n * Secrets. 'APP_KEY' and HASH_PEPPER must be backed up.\n */\n\nreturn [\n"
            . "    'APP_ENV' => 'local',          // local | production\n"
            . "    'APP_DEBUG' => true,\n"
            . "    'APP_KEY' => '" . $key . "',               // base64:<32 random bytes>\n"
            . ($previous === '' ? '' : '    ' . $previous)
            . "    'HASH_PEPPER' => '" . $pepper . "',           // >= 32 random bytes\n\n"
            . "    'DB_HOST' => '127.0.0.1',\n"
            . "    'DB_PORT' => 3306,\n"
            . "    'DB_PASSWORD' => 'it\\'s a secret',\n"
            . "    'MAIL_FROM_NAME' => 'POTVMS — Verified Residence',\n"
            . "];\n";
    }

    /**
     * @return list<string>
     */
    private function leftovers(): array
    {
        return array_values(array_filter(scandir($this->dir) ?: [], static fn (string $f): bool => str_contains($f, '.rotate-')));
    }

    public function testRewritesTheKeysAppendsTheOldKeyAndLeavesEverythingElseUntouched(): void
    {
        $oldKey = Crypto::generateConfigKey();
        $oldPepper = Hasher::generatePepper();
        $path = $this->envFile(self::envSource($oldKey, $oldPepper));
        $originalText = (string) file_get_contents($path);
        $original = EnvFileUpdater::read($path);
        $newKey = Crypto::generateConfigKey();
        $newPepper = Hasher::generatePepper();
        $updater = new EnvFileUpdater();

        $prepared = $updater->prepare($path, ['APP_KEY' => $newKey, 'APP_PREVIOUS_KEYS' => [$oldKey], 'HASH_PEPPER' => $newPepper]);

        $this->assertFileExists($prepared);
        $this->assertSame(dirname($path), dirname($prepared), 'The copy sits next to env.php, so the rename is atomic.');
        $this->assertSame($originalText, file_get_contents($path), 'Nothing changes before install().');

        $updater->install($prepared, $path);

        $env = EnvFileUpdater::read($path);
        $this->assertSame($newKey, $env['APP_KEY']);
        $this->assertSame([$oldKey], $env['APP_PREVIOUS_KEYS']);
        $this->assertSame($newPepper, $env['HASH_PEPPER']);
        $this->assertSame(
            array_diff_key($original, array_flip(['APP_KEY', 'APP_PREVIOUS_KEYS', 'HASH_PEPPER'])),
            array_diff_key($env, array_flip(['APP_KEY', 'APP_PREVIOUS_KEYS', 'HASH_PEPPER'])),
        );
        $text = (string) file_get_contents($path);
        $untouched = static fn (string $t): array => array_values(array_filter(
            explode("\n", $t),
            static fn (string $line): bool => !str_contains($line, "'APP_KEY' =>")
                && !str_contains($line, 'APP_PREVIOUS_KEYS')
                && !str_contains($line, "'HASH_PEPPER' =>"),
        ));
        $this->assertSame($untouched($originalText), $untouched($text), 'Every other line, comment included, is byte-for-byte the same.');
        $this->assertStringContainsString("'APP_KEY' => '" . $newKey . "',               // base64:<32 random bytes>", $text);
        $this->assertStringContainsString("'APP_PREVIOUS_KEYS' => ['" . $oldKey . "'],     // retired APP_KEYs", $text);
        $this->assertStringNotContainsString($oldPepper, $text, 'The old pepper is discarded.');
        $this->assertSame([], $this->leftovers());
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0600, fileperms($path) & 0777, 'env.php keeps its 0600 permissions.');
        }

        $newerKey = Crypto::generateConfigKey();
        $updater->install($updater->prepare($path, ['APP_KEY' => $newerKey, 'APP_PREVIOUS_KEYS' => [$oldKey, $newKey]]), $path);
        $env = EnvFileUpdater::read($path);
        $this->assertSame($newerKey, $env['APP_KEY']);
        $this->assertSame([$oldKey, $newKey], $env['APP_PREVIOUS_KEYS'], 'A second rotation appends again.');
        $this->assertSame($newPepper, $env['HASH_PEPPER'], 'A key-only rotation keeps the pepper.');
    }

    public function testAddsPreviousKeysToAnOlderEnvFileAndKeepsItsLineEndings(): void
    {
        $oldKey = Crypto::generateConfigKey();
        $path = $this->envFile(str_replace("\n", "\r\n", self::envSource($oldKey, Hasher::generatePepper(), '')));
        $newKey = Crypto::generateConfigKey();
        $updater = new EnvFileUpdater();

        $updater->install($updater->prepare($path, ['APP_KEY' => $newKey, 'APP_PREVIOUS_KEYS' => [$oldKey]]), $path);

        $text = (string) file_get_contents($path);
        $this->assertSame([$oldKey], EnvFileUpdater::read($path)['APP_PREVIOUS_KEYS']);
        $this->assertStringContainsString(
            "// base64:<32 random bytes>\r\n    'APP_PREVIOUS_KEYS' => ['" . $oldKey . "'],\r\n    'HASH_PEPPER'",
            $text,
        );
        $this->assertSame(0, preg_match("/(?<!\r)\n/", $text), 'Only CRLF line endings.');
    }

    public function testAnEntryThatCannotBeLocatedExactlyOnceIsRefusedAndNothingIsWritten(): void
    {
        $key = Crypto::generateConfigKey();
        $source = self::envSource($key, Hasher::generatePepper());
        $sources = [
            'duplicate' => str_replace("    'APP_DEBUG' => true,\n", "    // 'APP_KEY' => 'base64:example',\n    'APP_DEBUG' => true,\n", $source),
            'expression' => str_replace("'APP_KEY' => '" . $key . "'", "'APP_KEY' => getenv('APP_KEY') ?: '" . $key . "'", $source),
        ];
        foreach ($sources as $case => $source) {
            $path = $this->envFile($source, $case . '.php');
            try {
                (new EnvFileUpdater())->prepare($path, ['APP_KEY' => Crypto::generateConfigKey(), 'APP_PREVIOUS_KEYS' => [$key]]);
                $this->fail("The {$case} APP_KEY entry was rewritten.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Could not safely locate APP_KEY', $e->getMessage());
                $this->assertStringNotContainsString($key, $e->getMessage(), 'The error never shows a key.');
            }
            $this->assertSame($source, file_get_contents($path));
        }
        $this->assertSame([], $this->leftovers());

        $this->expectException(\RuntimeException::class);
        EnvFileUpdater::read($this->dir . '/missing.php');
    }
}
