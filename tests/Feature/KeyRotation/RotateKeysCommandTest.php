<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Database\MigrationRunner;
use App\Services\EnvFileUpdater;
use PHPUnit\Framework\TestCase;
use Tests\Support\AccountsFactory;
use Tests\Support\Factory;

/**
 * FR12 / POTVMS.md §5.15 "Encryption key backup and rotation procedure" (open item "a tool to
 * rotate encryption keys"): bin/rotate-keys.php as an operator runs it, in a subprocess.
 *
 * - Usage errors and the safety refusals (no --confirm; config/env.php under APP_ENV=testing;
 *   rotating the configured database while writing the keys elsewhere; an env file that does
 *   not hold the running keys; a missing database).
 * - --dry-run against the test database writes nothing and leaves the env file alone.
 * - A real run on a scratch copy (--database, --env-file): the copy is re-encrypted and
 *   rehashed, reset links and rate-limit counters are invalidated, security.key_rotation is
 *   audited in it, and the env file gets the new APP_KEY and HASH_PEPPER with the old key
 *   appended to APP_PREVIOUS_KEYS. No secret is ever printed.
 *
 * Not a FeatureTestCase: the command commits, so the real run targets a scratch database that
 * is dropped afterwards and never the shared test database.
 */
final class RotateKeysCommandTest extends TestCase
{
    private const BASE_PATH = __DIR__ . '/../../..';

    private Container $container;
    private Config $config;
    private string $dir;
    private string $envFile;
    private ?string $scratch = null;

    protected function setUp(): void
    {
        $this->container = Bootstrap::createContainer(self::BASE_PATH, new ArraySessionStore());
        $this->config = $this->container->get(Config::class);
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-rotate-cli-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->envFile = $this->writeEnv((string) $this->config->get('app.key'), (string) $this->config->get('app.hash_pepper'));
    }

    protected function tearDown(): void
    {
        if ($this->scratch !== null) {
            $db = $this->config->require('database');
            $pdo = new \PDO(sprintf('mysql:host=%s;port=%d', $db['host'], $db['port']), $db['user'], $db['password']);
            $pdo->exec('DROP DATABASE IF EXISTS `' . $this->scratch . '`');
        }
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
    }

    /**
     * A minimal env file holding the running keys (no database or mail credentials) plus two
     * entries that must survive a rotation untouched.
     */
    private function writeEnv(string $key, string $pepper, string $name = 'env.php'): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n"
            . "    'APP_ENV' => 'local',\n"
            . "    'APP_KEY' => " . var_export($key, true) . ",   // base64:<32 random bytes>\n"
            . "    'APP_PREVIOUS_KEYS' => " . var_export(array_values((array) $this->config->get('app.previous_keys', [])), true) . ",\n"
            . "    'HASH_PEPPER' => " . var_export($pepper, true) . ",\n"
            . "    'DB_HOST' => '127.0.0.1',\n"
            . "    'MAIL_FROM_NAME' => 'POTVMS — Verified Residence',\n"
            . "];\n");
        @chmod($path, 0600);

        return $path;
    }

    /**
     * Run bin/rotate-keys.php under APP_ENV=testing.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string} [exit code, stdout + stderr]
     */
    private function command(array $args): array
    {
        $env = getenv();
        $env['APP_ENV'] = 'testing';
        $process = proc_open(
            [PHP_BINARY, self::BASE_PATH . '/bin/rotate-keys.php', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            self::BASE_PATH,
            $env,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function assertNoSecretIn(string $output, string ...$secrets): void
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $output, 'A secret was printed.');
            $this->assertStringNotContainsString(substr($secret, 7, 20), $output, 'Part of a secret was printed.');
        }
    }

    public function testUsageErrorsAndSafetyRefusals(): void
    {
        $envBefore = (string) file_get_contents($this->envFile);
        $otherEnv = $this->writeEnv(Crypto::generateConfigKey(), Hasher::generatePepper(), 'other.php');
        $cases = [
            [[], 2, 'Nothing to rotate'],
            [['--key', '--bogus'], 2, 'Unknown argument: --bogus'],
            [['--key', '--env-file=' . $this->envFile], 2, 'needs --confirm'],
            [['--key', '--dry-run'], 2, 'APP_ENV=testing'],
            [['--pepper', '--confirm', '--env-file=' . $this->envFile], 2, 'must rewrite config/env.php'],
            [['--key', '--dry-run', '--env-file=' . $otherEnv], 2, 'does not hold'],
            [['--key', '--dry-run', '--env-file=' . $this->envFile, '--database=potvms_no_such_db_' . bin2hex(random_bytes(3))], 2, 'does not exist'],
            [['--key', '--dry-run', '--env-file=' . $this->envFile, '--database=bad-name;'], 2, 'invalid database name'],
            [['--key', '--dry-run', '--env-file=' . $this->dir . '/missing.php'], 2, 'env file not found'],
        ];
        foreach ($cases as [$args, $code, $message]) {
            [$exit, $output] = $this->command($args);
            $this->assertSame($code, $exit, implode(' ', $args) . "\n" . $output);
            $this->assertStringContainsString($message, $output, implode(' ', $args));
        }
        $this->assertSame($envBefore, file_get_contents($this->envFile), 'A refused run never touches the env file.');
    }

    public function testDryRunAgainstTheTestDatabaseChangesNothing(): void
    {
        $envBefore = (string) file_get_contents($this->envFile);
        $db = $this->container->get(Database::class);
        $since = (string) $db->fetchValue('SELECT NOW(6)');

        [$exit, $output] = $this->command(['--key', '--pepper', '--dry-run', '--env-file=' . $this->envFile]);

        // The verdict depends on what other runs committed to the shared test database; the
        // command must report it either way and change nothing.
        $this->assertContains($exit, [0, 1], $output);
        $this->assertStringContainsString('DRY RUN, nothing is written', $output);
        $this->assertMatchesRegularExpression('/DRY RUN finished in [\d.]+ s: a real run would (succeed|FAIL)/', $output);
        $this->assertSame($envBefore, file_get_contents($this->envFile));
        $this->assertSame([], $db->fetchAll(
            'SELECT id FROM audit_logs WHERE action = ? AND created_at >= ?',
            ['security.key_rotation', $since],
        ));
        $this->assertNoSecretIn($output, (string) $this->config->get('app.key'), (string) $this->config->get('app.hash_pepper'));
    }

    public function testARealRunRotatesADatabaseCopyAndRewritesTheEnvFile(): void
    {
        $databaseConfig = $this->config->require('database');
        $this->scratch = 'potvms_rotate_' . bin2hex(random_bytes(4));
        $scratchConfig = ['name' => $this->scratch] + $databaseConfig;
        try {
            MigrationRunner::createDatabaseIfMissing($scratchConfig);
        } catch (\PDOException $e) {
            $this->scratch = null;
            $this->markTestSkipped('The test database account cannot create a scratch database: ' . $e->getMessage());
        }
        (new MigrationRunner(MigrationRunner::connect($scratchConfig), self::BASE_PATH . '/database/migrations'))->migrate();
        $scratchDb = new Database($scratchConfig);
        $this->container->instance(Database::class, $scratchDb);
        $factory = new Factory($this->container, $scratchDb);
        $tenant = $factory->tenant();
        (new AccountsFactory($factory))->resetToken($tenant['user_id']);
        $scratchDb->insert('login_attempts', [
            'bucket' => 'login',
            'key_hash' => $factory->hasher()->lookup('someone', Hasher::KIND_GENERIC),
            'ip_address' => '203.0.113.10',
            'attempted_at' => date('Y-m-d H:i:s'),
        ]);
        $oldKey = (string) $this->config->get('app.key');
        $oldPepper = (string) $this->config->get('app.hash_pepper');
        $envBefore = EnvFileUpdater::read($this->envFile);

        [$exit, $output] = $this->command(['--key', '--pepper', '--confirm', '--env-file=' . $this->envFile, '--database=' . $this->scratch]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Backup skipped: rotating a copy', $output);
        $this->assertStringContainsString('KEYS ROTATED', $output);
        $this->assertMatchesRegularExpression('/tenant_profiles\.national_id_encrypted\s+1\b/', $output);
        $this->assertMatchesRegularExpression('/tenant_profiles\.national_id_hash\s+1\b/', $output);

        $env = EnvFileUpdater::read($this->envFile);
        $this->assertNotSame($oldKey, $env['APP_KEY']);
        $this->assertNotSame($oldPepper, $env['HASH_PEPPER']);
        $this->assertSame([...$envBefore['APP_PREVIOUS_KEYS'], $oldKey], $env['APP_PREVIOUS_KEYS'], 'The old key is kept for old backups.');
        $this->assertSame(
            array_diff_key($envBefore, array_flip(['APP_KEY', 'APP_PREVIOUS_KEYS', 'HASH_PEPPER'])),
            array_diff_key($env, array_flip(['APP_KEY', 'APP_PREVIOUS_KEYS', 'HASH_PEPPER'])),
        );
        $this->assertSame([], array_values(array_filter(scandir($this->dir) ?: [], static fn (string $f): bool => str_contains($f, '.rotate-'))));
        $this->assertNoSecretIn($output, $oldKey, $oldPepper, (string) $env['APP_KEY'], (string) $env['HASH_PEPPER']);

        $newKeyring = Crypto::fromConfig((string) $env['APP_KEY'], $env['APP_PREVIOUS_KEYS']);
        $newHasher = new Hasher((string) $env['HASH_PEPPER']);
        $profile = (array) $scratchDb->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertStringStartsWith($newKeyring->currentPrefix(), (string) $profile['national_id_encrypted']);
        $newKeyOnly = new Crypto(Crypto::decodeConfigKey((string) $env['APP_KEY']));
        $this->assertSame($tenant['national_id'], $newKeyOnly->decrypt((string) $profile['national_id_encrypted']));
        $this->assertSame($newHasher->lookup($tenant['national_id'], Hasher::KIND_NATIONAL_ID), $profile['national_id_hash']);
        try {
            Crypto::fromConfig($oldKey)->decrypt((string) $profile['full_name_encrypted']);
            $this->fail('The old key still decrypts the rotated copy.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unknown encryption key id', $e->getMessage());
        }
        $this->assertNotNull($scratchDb->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$tenant['user_id']]));
        $this->assertSame([], $scratchDb->fetchAll('SELECT id FROM login_attempts'));

        $entries = $scratchDb->fetchAll('SELECT * FROM audit_logs WHERE action = ?', ['security.key_rotation']);
        $this->assertCount(1, $entries, 'A fresh scratch database holds exactly this rotation.');
        $this->assertSame('system', $entries[0]['actor_role']);
        $this->assertSame('cli:rotate-keys', $entries[0]['user_agent']);
        $context = (array) json_decode((string) $entries[0]['context'], true);
        $this->assertSame(['key', 'pepper'], $context['rotated']);
        $this->assertSame(Crypto::fromConfig($oldKey)->keyId(), $context['old_key_id']);
        $this->assertSame($newKeyring->keyId(), $context['new_key_id']);
        $this->assertSame($newHasher->pepperId(), $context['new_pepper_id']);
        $this->assertNoSecretIn((string) $entries[0]['context'], $oldKey, $oldPepper, (string) $env['APP_KEY'], (string) $env['HASH_PEPPER']);
    }
}
