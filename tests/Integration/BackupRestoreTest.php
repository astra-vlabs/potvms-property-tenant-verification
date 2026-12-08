<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\RequestContext;
use App\Repositories\AuditLogRepository;
use App\Services\BackupService;
use PHPUnit\Framework\TestCase;

/**
 * TC10 / TC17 — FR12 backup and recovery (POTVMS.md §5.15): a real encrypted backup of the
 * test database is taken with mysqldump, verified, restored into a scratch database with the
 * mysql client, and the restore is verified against the manifest (per-table row counts and
 * spot-check keys match the pre-backup state). Tampering and unsafe targets are refused, and
 * the bin/restore.php runbook command works end to end.
 *
 * Skipped with a clear message when mysqldump or the mysql client is not available.
 */
final class BackupRestoreTest extends TestCase
{
    private const SCRATCH_DB = 'potvms_restore_test';
    private const BASE_PATH = __DIR__ . '/../..';

    private static Container $container;
    private static BackupService $backups;
    private static string $directory;

    /** @var array{file: string, manifest: string, bytes: int, sha256: string, tables: int, rows: int, seconds: float}|null */
    private static ?array $backup = null;

    public static function setUpBeforeClass(): void
    {
        self::$container = Bootstrap::createContainer(self::BASE_PATH, new ArraySessionStore());
        self::$container->get(RequestContext::class)->setCli('backup-restore-test');
        self::$backups = self::$container->get(BackupService::class);
        self::$directory = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-backup-test-' . bin2hex(random_bytes(6));
    }

    public static function tearDownAfterClass(): void
    {
        self::dropScratchDatabase();
        foreach (glob(self::$directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir(self::$directory)) {
            rmdir(self::$directory);
        }
    }

    protected function setUp(): void
    {
        if (!self::$backups->dumpToolAvailable() || !self::$backups->clientToolAvailable()) {
            $this->markTestSkipped('mysqldump / mysql client not found: set MYSQLDUMP_PATH and MYSQL_PATH in config/env.php to run TC10/TC17.');
        }
        if (self::$backup === null) {
            self::$backup = self::$backups->backup(self::$directory);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        /** @var array{manifest: string} $backup */
        $backup = self::$backup;

        return (array) json_decode((string) file_get_contents($backup['manifest']), true);
    }

    private static function dropScratchDatabase(): void
    {
        $config = self::$container->get(Config::class)->require('database');
        $pdo = new \PDO(sprintf('mysql:host=%s;port=%d', $config['host'], $config['port']), $config['user'], $config['password']);
        $pdo->exec('DROP DATABASE IF EXISTS `' . self::SCRATCH_DB . '`');
    }

    public function testBackupIsEncryptedVerifiedAndDescribedByAManifest(): void
    {
        $backup = (array) self::$backup;
        $this->assertMatchesRegularExpression('/potvms-\d{8}-\d{6}(-\d+)?\.sql\.gz\.enc$/', $backup['file']);
        $this->assertFileExists($backup['file']);

        $raw = (string) file_get_contents($backup['file']);
        $this->assertStringStartsWith(BackupService::FORMAT . "\n", $raw);
        $this->assertStringNotContainsString('CREATE TABLE', $raw, 'the SQL must not be readable without the key');
        $this->assertStringNotContainsString('audit_logs', $raw);

        $manifest = self::manifest();
        $this->assertSame(BackupService::FORMAT, $manifest['format']);
        $this->assertSame(hash_file('sha256', $backup['file']), $manifest['sha256']);
        $this->assertTrue($manifest['verified']);
        $this->assertContains('001_create_institutions_and_users.sql', $manifest['migrations']);
        foreach (['users', 'institutions', 'audit_logs', 'tenancies', 'certificates', 'settings', 'migrations'] as $table) {
            $this->assertArrayHasKey($table, $manifest['tables']);
        }
        $this->assertGreaterThanOrEqual(2, $manifest['triggers'], 'the append-only audit triggers are in the dump');
        $this->assertSame(count($manifest['migrations']), $manifest['tables']['migrations']['rows']);
        $this->assertSame(16, strlen((string) $manifest['key_id']));

        $verified = self::$backups->verify($backup['file']);
        $this->assertSame($manifest['sql_sha256'], $verified['sql_sha256']);
    }

    public function testTamperedOrTruncatedBackupsAreDetected(): void
    {
        $backup = (array) self::$backup;
        $lines = explode("\n", rtrim((string) file_get_contents($backup['file']), "\n"));

        $tampered = self::$directory . '/tampered.sql.gz.enc';
        $chunk = $lines[1];
        $position = intdiv(strlen($chunk), 2);
        $lines[1] = substr($chunk, 0, $position) . ($chunk[$position] === 'A' ? 'B' : 'A') . substr($chunk, $position + 1);
        file_put_contents($tampered, implode("\n", $lines) . "\n");
        try {
            self::$backups->verify($tampered);
            $this->fail('A tampered backup verified.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/authentication|out of sequence|decompressed/', $e->getMessage());
        }

        $original = explode("\n", rtrim((string) file_get_contents($backup['file']), "\n"));
        $truncated = self::$directory . '/truncated.sql.gz.enc';
        file_put_contents($truncated, implode("\n", array_slice($original, 0, -1)) . "\n");
        try {
            self::$backups->verify($truncated);
            $this->fail('A truncated backup verified.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/truncated|last chunk|mysqldump header/', $e->getMessage());
        }
    }

    public function testRestoreIntoAScratchDatabaseMatchesTheManifest(): void
    {
        self::dropScratchDatabase();
        $startedAt = (string) self::$container->get(Database::class)->fetchValue('SELECT NOW(6)');
        $progress = [];

        $collect = static function (string $line) use (&$progress): void {
            $progress[] = $line;
        };
        $report = self::$backups->restore((string) self::$backup['file'], self::SCRATCH_DB, false, $collect);

        $manifest = self::manifest();
        $mismatches = array_filter($report['tables'], static fn (array $t): bool => !$t['ok']);
        $this->assertTrue($report['ok'], 'restore verification failed: ' . json_encode($mismatches));
        $this->assertSame($manifest['total_rows'], $report['restored_rows']);
        $this->assertCount(count($manifest['tables']), $report['tables']);
        foreach ($report['tables'] as $table) {
            $this->assertSame($manifest['tables'][$table['table']]['rows'], $table['actual'], "row count of {$table['table']}");
            $this->assertTrue($table['samples'], "spot-check keys of {$table['table']}");
        }
        $this->assertArrayHasKey('restore', $report['timings']);
        $this->assertNotEmpty($progress);

        // The restored copy is a working database: settings readable, audit log still append-only.
        $config = self::$container->get(Config::class)->require('database');
        $restored = new Database(['name' => self::SCRATCH_DB] + $config);
        $this->assertSame('90', (string) $restored->fetchValue("SELECT value FROM settings WHERE `key` = 'certificate_validity_days'"));
        if ((int) $manifest['tables']['audit_logs']['rows'] > 0) {
            try {
                $restored->run("UPDATE audit_logs SET outcome = 'failed' LIMIT 1");
                $this->fail('The restored audit log accepted an UPDATE.');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $entry = self::$container->get(AuditLogRepository::class)->latestByAction('backup.restore');
        $this->assertNotNull($entry, 'the restore is audited');
        $this->assertGreaterThanOrEqual($startedAt, (string) $entry['created_at']);
        $this->assertSame('success', $entry['outcome']);
        $this->assertStringContainsString(self::SCRATCH_DB, (string) $entry['context']);
    }

    public function testUnsafeTargetsAreRefusedWithoutForce(): void
    {
        $live = (string) self::$container->get(Config::class)->get('database.name');
        try {
            self::$backups->restore((string) self::$backup['file'], $live);
            $this->fail('Restoring over the live database was not refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to restore over the live database', $e->getMessage());
        }

        self::dropScratchDatabase();
        self::$backups->restore((string) self::$backup['file'], self::SCRATCH_DB);
        try {
            self::$backups->restore((string) self::$backup['file'], self::SCRATCH_DB);
            $this->fail('Restoring into a non-empty database was not refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already contains', $e->getMessage());
        }
        $this->assertTrue(self::$backups->restore((string) self::$backup['file'], self::SCRATCH_DB, true)['ok'], '--force overwrites');
    }

    public function testRestoreCommandRunsTheDocumentedProcedure(): void
    {
        $php = escapeshellarg(PHP_BINARY);
        $script = escapeshellarg(self::BASE_PATH . '/bin/restore.php');
        $file = escapeshellarg((string) self::$backup['file']);
        putenv('APP_ENV=testing');

        exec("{$php} {$script} --verify {$file} 2>&1", $verifyOutput, $verifyCode);
        $this->assertSame(0, $verifyCode, implode("\n", $verifyOutput));
        $this->assertStringContainsString('INTEGRITY OK', implode("\n", $verifyOutput));

        exec("{$php} {$script} {$file} --database=" . self::SCRATCH_DB . ' --force 2>&1', $output, $code);
        $text = implode("\n", $output);
        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('RESTORE VERIFIED', $text);
        $this->assertMatchesRegularExpression('/audit_logs\s+\d+\s+\d+\s+ok\s+ok/', $text);

        exec("{$php} {$script} 2>&1", $usage, $usageCode);
        $this->assertSame(2, $usageCode);
        $this->assertStringContainsString('Usage', implode("\n", $usage));
    }
}
