<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Container;
use App\Core\Crypto;
use App\Core\RequestContext;
use App\Core\Storage;
use App\Repositories\AuditLogRepository;
use App\Services\BackupService;
use PHPUnit\Framework\TestCase;

/**
 * FR12 / POTVMS.md §5.15 file backups (review finding "GAP FR12 §5.15: backups cover only the
 * database; uploaded documents and certificate PDFs are not backed up"), TC10 / TC17 for files:
 * storage/documents and storage/certificates of a temporary storage root are archived,
 * gzipped and encrypted with the chunked AES-256-GCM scheme, described by a per-file SHA-256
 * manifest, restored into another directory and compared file by file. Tampering, unsafe
 * targets and a manifest that disagrees with the archive are refused or reported, and the
 * bin/restore.php --files runbook command works end to end.
 */
final class FileBackupTest extends TestCase
{
    private const BASE_PATH = __DIR__ . '/../..';
    private const MARKER = 'PLAINTEXT-MARKER-7Q4Z';

    private static Container $container;
    private static BackupService $backups;
    private static string $root;

    /** @var array{file: string, manifest: string, bytes: int, sha256: string, files: int, total_bytes: int, seconds: float} */
    private static array $backup;

    /** @var array<string, string> archive path => sha256 of the source file */
    private static array $sources = [];

    public static function setUpBeforeClass(): void
    {
        self::$root = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-file-backup-test-' . bin2hex(random_bytes(6));
        $longDirectory = 'documents/' . str_repeat('d', 70) . '/' . str_repeat('e', 40);
        $files = [
            'documents/2026/09/0b5e4a52-1c7d-4f7e-9a61-6f0f2d1c9e01.pdf' => '%PDF-1.4 ' . self::MARKER . ' ' . random_bytes(2048),
            'documents/2026/09/5d8f7c11-2b3a-4c55-8e0d-1a2b3c4d5e6f.png' => random_bytes(5 * 1024 * 1024), // > one 4 MiB chunk
            'documents/2026/10/empty.pdf' => '',
            $longDirectory . '/' . str_repeat('f', 60) . '.pdf' => 'a path longer than 100 bytes uses the ustar prefix',
            'certificates/2026/POR-2026-TEST01.pdf' => '%PDF-1.4 certificate',
            'certificates/.gitkeep' => '',
        ];
        foreach ($files as $name => $contents) {
            self::put(self::$root . '/storage/' . $name, $contents);
            self::$sources[$name] = hash('sha256', $contents);
        }
        ksort(self::$sources, SORT_STRING);
        self::put(self::$root . '/storage/sessions/sess_abc', 'not backed up');
        self::put(self::$root . '/storage/logs/app.log', 'not backed up');

        self::$container = Bootstrap::createContainer(self::BASE_PATH, new ArraySessionStore());
        /** @var array<string, mixed> $items */
        $items = require self::BASE_PATH . '/config/config.php';
        $items['backup']['directory'] = self::$root . '/backups';
        self::$container->instance(Config::class, new Config($items));
        self::$container->instance(Storage::class, new Storage(self::$root . '/storage'));
        self::$container->get(RequestContext::class)->setCli('file-backup-test');
        self::$backups = self::$container->get(BackupService::class);
        self::$backup = self::$backups->backupFiles();
    }

    public static function tearDownAfterClass(): void
    {
        if (!is_dir(self::$root)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir(self::$root);
    }

    private static function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return (array) json_decode((string) file_get_contents(self::$backup['manifest']), true);
    }

    /**
     * sha256 of every file under <root>/documents and <root>/certificates, by archive path.
     *
     * @return array<string, string>
     */
    private static function hashesUnder(string $root): array
    {
        $hashes = [];
        foreach (BackupService::FILE_SOURCES as $source) {
            if (!is_dir($root . '/' . $source)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $source, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
                $hashes[$relative] = (string) hash_file('sha256', $item->getPathname());
            }
        }
        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    public function testArchiveIsEncryptedVerifiedAndDescribedByAPerFileManifest(): void
    {
        $this->assertMatchesRegularExpression('#/potvms-files-\d{8}-\d{6}(-\d+)?\.tar\.gz\.enc$#', self::$backup['file']);
        $raw = (string) file_get_contents(self::$backup['file']);
        $this->assertStringStartsWith(BackupService::FILES_FORMAT . "\n", $raw);
        $this->assertStringNotContainsString(self::MARKER, $raw, 'file contents must not be readable without the key');
        $this->assertStringNotContainsString('POR-2026-TEST01', $raw);
        $this->assertStringNotContainsString('ustar', $raw);

        $manifest = self::manifest();
        $this->assertSame(BackupService::FILES_FORMAT, $manifest['format']);
        $this->assertSame(hash_file('sha256', self::$backup['file']), $manifest['sha256']);
        $this->assertTrue($manifest['verified']);
        $this->assertSame(16, strlen((string) $manifest['key_id']));
        $this->assertGreaterThanOrEqual(2, $manifest['chunks']);
        $this->assertSame(count(self::$sources), $manifest['file_count']);
        $this->assertSame(array_sum(array_column($manifest['files'], 'bytes')), $manifest['total_bytes']);
        $this->assertSame(self::$sources, array_map(static fn (array $f): string => $f['sha256'], $manifest['files']));
        foreach ($manifest['files'] as $name => $entry) {
            $this->assertSame(filesize(self::$root . '/storage/' . $name), $entry['bytes'], "size of {$name}");
        }
        $this->assertSame(5 * 1024 * 1024, $manifest['files']['documents/2026/09/5d8f7c11-2b3a-4c55-8e0d-1a2b3c4d5e6f.png']['bytes']);
        $this->assertArrayNotHasKey('sessions/sess_abc', $manifest['files'], 'sessions and logs are not backed up');

        $verified = self::$backups->verifyFiles(self::$backup['file']);
        $this->assertTrue($verified['manifest_checked']);
        $this->assertSame(count(self::$sources), $verified['files']);
        $this->assertSame($manifest['tar_sha256'], $verified['tar_sha256']);
    }

    public function testRestoreIntoAnotherDirectoryReproducesEveryFile(): void
    {
        $target = self::$root . '/restore-' . bin2hex(random_bytes(4));
        $progress = [];
        $collect = static function (string $line) use (&$progress): void {
            $progress[] = $line;
        };

        $report = self::$backups->restoreFiles(self::$backup['file'], $target, false, $collect);

        $this->assertTrue($report['ok'], (string) json_encode($report));
        $this->assertSame(count(self::$sources), $report['restored']);
        $this->assertSame(
            ['documents' => ['expected' => 4, 'restored' => 4], 'certificates' => ['expected' => 2, 'restored' => 2]],
            $report['sources'],
        );
        $this->assertSame([], $report['mismatched']);
        $this->assertSame(self::$sources, self::hashesUnder($target), 'every restored file has the sha256 of its source');
        $this->assertSame(self::hashesUnder(self::$root . '/storage'), self::hashesUnder($target));
        $this->assertFileDoesNotExist($target . '/sessions/sess_abc');
        $this->assertNotEmpty($progress);

        $entry = self::$container->get(AuditLogRepository::class)->latestByAction('backup.restore_files');
        $this->assertNotNull($entry, 'the restore is audited');
        $this->assertSame('success', $entry['outcome']);
        $this->assertStringContainsString('"restored_files":' . count(self::$sources), (string) $entry['context']);
    }

    public function testDecryptedArchiveIsAStandardTarThatPharDataCanRead(): void
    {
        $crypto = self::$container->get(Crypto::class);
        $lines = explode("\n", rtrim((string) file_get_contents(self::$backup['file']), "\n"));
        array_shift($lines);
        $gzip = implode('', array_map(static fn (string $line): string => substr($crypto->decrypt($line), 5), $lines));
        $tar = self::$root . '/plain-' . bin2hex(random_bytes(4)) . '.tar';
        file_put_contents($tar, (string) gzdecode($gzip));

        $found = [];
        $archive = new \PharData($tar);
        foreach (new \RecursiveIteratorIterator($archive) as $entry) {
            /** @var \PharFileInfo $entry */
            $name = substr(str_replace('\\', '/', $entry->getPathname()), strlen('phar://' . str_replace('\\', '/', $tar) . '/'));
            $found[$name] = hash('sha256', (string) file_get_contents($entry->getPathname()));
        }
        unset($archive, $entry);
        \PharData::unlinkArchive($tar);
        ksort($found, SORT_STRING);

        $this->assertSame(self::$sources, $found);
    }

    public function testTamperedArchivesAndDisagreeingManifestsAreRefused(): void
    {
        $directory = self::$root . '/tamper-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $lines = explode("\n", rtrim((string) file_get_contents(self::$backup['file']), "\n"));
        $position = intdiv(strlen($lines[1]), 2);
        $lines[1] = substr($lines[1], 0, $position) . ($lines[1][$position] === 'A' ? 'B' : 'A') . substr($lines[1], $position + 1);
        $tampered = $directory . '/potvms-files-20260101-000000.tar.gz.enc';
        file_put_contents($tampered, implode("\n", $lines) . "\n");
        try {
            self::$backups->verifyFiles($tampered);
            $this->fail('A tampered archive verified.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/authentication|out of sequence|decompressed/', $e->getMessage());
        }
        copy(self::$backup['manifest'], BackupService::manifestPath($tampered));
        try {
            self::$backups->restoreFiles($tampered, $directory . '/target');
            $this->fail('An archive that does not match its manifest was restored.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not match its manifest checksum', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($directory . '/target');

        $original = explode("\n", rtrim((string) file_get_contents(self::$backup['file']), "\n"));
        $truncated = $directory . '/potvms-files-20260101-000001.tar.gz.enc';
        file_put_contents($truncated, implode("\n", array_slice($original, 0, -1)) . "\n");
        try {
            self::$backups->verifyFiles($truncated);
            $this->fail('A truncated archive verified.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/truncated|last chunk|incomplete/', $e->getMessage());
        }
        try { // a file archive is not a database backup
            self::$backups->verify(self::$backup['file']);
            $this->fail('A file archive was accepted as a database backup.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not a POTVMS backup file', $e->getMessage());
        }

        // The archive is intact but the manifest disagrees about one file: that file is not
        // moved into place and the restore fails verification; the others are restored.
        $copy = $directory . '/potvms-files-20260101-000002.tar.gz.enc';
        copy(self::$backup['file'], $copy);
        $manifest = self::manifest();
        $manifest['files']['certificates/2026/POR-2026-TEST01.pdf']['sha256'] = str_repeat('0', 64);
        file_put_contents(BackupService::manifestPath($copy), (string) json_encode($manifest));
        $report = self::$backups->restoreFiles($copy, $directory . '/partial');
        $this->assertFalse($report['ok']);
        $this->assertSame(['certificates/2026/POR-2026-TEST01.pdf'], $report['mismatched']);
        $this->assertFileDoesNotExist($directory . '/partial/certificates/2026/POR-2026-TEST01.pdf');
        $this->assertFileDoesNotExist($directory . '/partial/certificates/2026/POR-2026-TEST01.pdf.part');
        $this->assertSame(count(self::$sources) - 1, $report['restored']);
        $this->assertSame('failed', self::$container->get(AuditLogRepository::class)->latestByAction('backup.restore_files')['outcome'] ?? null);

        // A manifest naming a path outside the target is refused before anything is written.
        $manifest = self::manifest();
        $manifest['files']['documents/../../escape.pdf'] = ['bytes' => 1, 'sha256' => str_repeat('0', 64)];
        file_put_contents(BackupService::manifestPath($copy), (string) json_encode($manifest));
        try {
            self::$backups->restoreFiles($copy, $directory . '/escape');
            $this->fail('A manifest with a path outside the target was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unsafe or unsupported path', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($directory . '/escape');
    }

    public function testUnsafeTargetsAreRefusedWithoutForce(): void
    {
        $before = self::hashesUnder(self::$root . '/storage');
        try {
            self::$backups->restoreFiles(self::$backup['file'], self::$root . '/storage/');
            $this->fail('Restoring over the live storage directory was not refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to restore over the live storage directory', $e->getMessage());
        }
        $this->assertSame($before, self::hashesUnder(self::$root . '/storage'));

        $target = self::$root . '/occupied-' . bin2hex(random_bytes(4));
        self::put($target . '/documents/2026/09/0b5e4a52-1c7d-4f7e-9a61-6f0f2d1c9e01.pdf', 'an older copy');
        self::put($target . '/documents/local-only.pdf', 'not in the backup');
        try {
            self::$backups->restoreFiles(self::$backup['file'], $target);
            $this->fail('Restoring into a directory that already holds documents was not refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already contains 2 file(s)', $e->getMessage());
        }
        $this->assertSame('an older copy', file_get_contents($target . '/documents/2026/09/0b5e4a52-1c7d-4f7e-9a61-6f0f2d1c9e01.pdf'));

        $report = self::$backups->restoreFiles(self::$backup['file'], $target, true);
        $this->assertTrue($report['ok'], '--force overwrites');
        $this->assertSame(['documents/local-only.pdf'], $report['extra'], 'files the backup does not contain are reported, not deleted');
        $overwritten = 'documents/2026/09/0b5e4a52-1c7d-4f7e-9a61-6f0f2d1c9e01.pdf';
        $this->assertSame(self::$sources[$overwritten], hash_file('sha256', $target . '/' . $overwritten));
    }

    public function testRestoreCommandRunsTheFilesMode(): void
    {
        $php = escapeshellarg(PHP_BINARY);
        $script = escapeshellarg(self::BASE_PATH . '/bin/restore.php');
        $file = escapeshellarg(self::$backup['file']);
        $target = self::$root . '/cli-' . bin2hex(random_bytes(4));
        putenv('APP_ENV=testing');

        exec("{$php} {$script} --verify {$file} 2>&1", $verifyOutput, $verifyCode);
        $this->assertSame(0, $verifyCode, implode("\n", $verifyOutput));
        $this->assertStringContainsString('INTEGRITY OK', implode("\n", $verifyOutput));
        $this->assertStringContainsString('every file matches the manifest', implode("\n", $verifyOutput));

        exec("{$php} {$script} --files {$file} --target=" . escapeshellarg($target) . ' 2>&1', $output, $code);
        $text = implode("\n", $output);
        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('FILES RESTORE VERIFIED: ' . count(self::$sources) . ' file(s)', $text);
        $this->assertMatchesRegularExpression('/documents\s+4\s+4\s+ok/', $text);
        $this->assertSame(self::$sources, self::hashesUnder($target));

        exec("{$php} {$script} --files {$file} --target=" . escapeshellarg($target) . ' 2>&1', $again, $againCode);
        $this->assertSame(1, $againCode);
        $this->assertStringContainsString('Use --force', implode("\n", $again));

        exec("{$php} {$script} --files {$file} 2>&1", $usage, $usageCode);
        $this->assertSame(2, $usageCode);
        $this->assertStringContainsString('--files <archive> --target=<dir>', implode("\n", $usage));
    }
}
