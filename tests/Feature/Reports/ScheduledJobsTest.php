<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Config;
use App\Core\Container;
use App\Core\RequestContext;
use App\Core\Storage;
use App\Jobs\BackupDatabaseJob;
use App\Jobs\BackupFilesJob;
use App\Jobs\JobRunner;
use App\Jobs\VerificationStatisticsJob;
use App\Services\BackupService;
use App\Services\ReportService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * POTVMS.md §8.5 scheduled jobs (daily verification statistics; backups with retention) and
 * §5.15 / FR12 backup housekeeping. Each job run is audited as cron.run. The full
 * backup → restore round trip is covered by tests/Integration/BackupRestoreTest (TC10, TC17).
 */
final class ScheduledJobsTest extends FeatureTestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $item
        ) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->tmp);
        parent::tearDown();
    }

    /**
     * A container for CLI work with backups directed to the temp directory.
     */
    private function cliContainer(): Container
    {
        $container = $this->container();
        /** @var array<string, mixed> $items */
        $items = require self::BASE_PATH . '/config/config.php';
        $items['backup']['directory'] = $this->tmp . '/backups';
        $container->instance(Config::class, new Config($items));
        $container->instance(Storage::class, new Storage($this->tmp));
        $container->get(RequestContext::class)->setCli('test');

        return $container;
    }

    public function testDailyStatisticsAreCountsOnly(): void
    {
        $reports = new ReportsFactory($this->factory);
        $verifier = $this->factory->user('institution.verifier');
        $bank = $reports->institutionOf($verifier);
        $school = $this->factory->institution('school', 'validity');
        $schoolVerifier = $this->factory->user('institution.verifier', ['institution_id' => $school]);
        $reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2021-07-07 09:00:00');
        $reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2021-07-07 23:59:59');
        $reports->verificationRecord($school, $schoolVerifier, 'no_match', 'school_enrolment', '2021-07-07 12:00:00', 'qr_token');
        $reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2021-07-08 00:00:00');
        $reports->auditEntry('public_verify.lookup', ['outcome' => 'no_match', 'created_at' => '2021-07-07 13:00:00']);

        $stats = $this->cliContainer()->get(ReportService::class)->dailyStatistics('2021-07-07');

        $this->assertSame('2021-07-07', $stats['date']);
        $this->assertSame(3, $stats['verifications']['total']);
        $this->assertSame(['verified_current' => 2, 'no_match' => 1], $stats['verifications']['by_outcome']);
        $this->assertSame(['bank' => 2, 'school' => 1], $stats['verifications']['by_institution_type']);
        $this->assertSame(['kyc' => 2, 'school_enrolment' => 1], $stats['verifications']['by_purpose']);
        $this->assertSame(1, $stats['verifications']['by_lookup_type']['qr_token']);
        $this->assertSame(['no_match' => 1], $stats['public_verify_lookups']);
        $this->assertSame(['issued' => 0, 'revoked' => 0, 'expired' => 0], $stats['certificates']);
    }

    public function testStatisticsJobWritesEachMissingDayOnceAndIsAudited(): void
    {
        $container = $this->cliContainer();
        $job = $container->get(VerificationStatisticsJob::class);
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');

        [$ok, $summary] = $runner->run($job);
        $this->assertTrue($ok, $summary);
        $this->assertStringStartsWith('wrote 7 statistics file(s)', $summary);
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');
        $file = $this->tmp . '/' . VerificationStatisticsJob::path($yesterday);
        $this->assertFileExists($file);
        $decoded = json_decode((string) file_get_contents($file), true);
        $this->assertSame($yesterday, $decoded['date']);
        $this->assertArrayHasKey('by_outcome', $decoded['verifications']);
        $this->assertFileDoesNotExist($this->tmp . '/' . VerificationStatisticsJob::path(date('Y-m-d')), 'today is not finished yet');

        [, $again] = $runner->run($job);
        $this->assertSame('up to date', $again);
        $this->assertAudited('cron.run', 'success', 'verification-statistics');
        $this->assertSame(2, $this->auditCount('cron.run'));
    }

    public function testBackupJobSkipsWhenARecentBackupExists(): void
    {
        $container = $this->cliContainer();
        mkdir($this->tmp . '/backups');
        file_put_contents($this->tmp . '/backups/potvms-' . date('Ymd-His', time() - 3600) . '.sql.gz.enc', BackupService::FORMAT . "\n");

        $summary = $container->get(BackupDatabaseJob::class)->run();

        $this->assertStringStartsWith('skipped: latest backup potvms-', $summary);
        $this->assertCount(1, glob($this->tmp . '/backups/*.enc') ?: []);
    }

    public function testPruneDeletesExpiredBackupsButAlwaysKeepsTheNewest(): void
    {
        $service = $this->cliContainer()->get(BackupService::class);
        $now = new \DateTimeImmutable('2026-09-24 02:00:00');
        $dir = $this->tmp . '/prune';
        mkdir($dir);
        foreach ([30, 20, 10, 1] as $days) {
            $this->fakeBackup($dir, $now->modify("-{$days} days"));
        }

        $this->assertSame(2, $service->prune($dir, 14, $now));
        $remaining = array_map('basename', glob($dir . '/*') ?: []);
        sort($remaining);
        $this->assertSame([
            'potvms-20260914-020000.manifest.json', 'potvms-20260914-020000.sql.gz.enc',
            'potvms-20260923-020000.manifest.json', 'potvms-20260923-020000.sql.gz.enc',
        ], $remaining);

        $old = $this->tmp . '/old';
        mkdir($old);
        $this->fakeBackup($old, $now->modify('-40 days'));
        $this->fakeBackup($old, $now->modify('-30 days'));
        $this->assertSame(1, $service->prune($old, 14, $now));
        $this->assertFileExists($old . '/potvms-20260825-020000.sql.gz.enc', 'the newest backup is kept even when expired');
    }

    public function testLatestBackupSummarisesTheManifest(): void
    {
        $service = $this->cliContainer()->get(BackupService::class);
        $this->assertNull($service->latestBackup($this->tmp));
        $this->fakeBackup($this->tmp, new \DateTimeImmutable('-3 days'));
        $this->fakeBackup($this->tmp, new \DateTimeImmutable('-2 hours'));

        $latest = $service->latestBackup($this->tmp);

        $this->assertNotNull($latest);
        $this->assertTrue($latest['verified']);
        $this->assertSame(26, $latest['tables']);
        $this->assertEqualsWithDelta(2.0, $latest['age_hours'], 0.2);
    }

    public function testVerifyAndRestoreRefuseForeignOrTamperedFiles(): void
    {
        $service = $this->cliContainer()->get(BackupService::class);
        $foreign = $this->tmp . '/potvms-20260101-000000.sql.gz.enc';
        file_put_contents($foreign, "-- MySQL dump\nINSERT INTO x VALUES (1);\n");
        try {
            $service->verify($foreign);
            $this->fail('A non-POTVMS file was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not a POTVMS backup file', $e->getMessage());
        }

        file_put_contents(BackupService::manifestPath($foreign), (string) json_encode([
            'format' => BackupService::FORMAT, 'sha256' => str_repeat('0', 64), 'sql_sha256' => 'x', 'tables' => [],
        ]));
        try {
            $service->restore($foreign, 'potvms_never_created');
            $this->fail('A file that does not match its manifest was restored.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not match its manifest checksum', $e->getMessage());
        }

        file_put_contents(BackupService::manifestPath($foreign), (string) json_encode([
            'format' => BackupService::FORMAT, 'sha256' => hash_file('sha256', $foreign), 'sql_sha256' => 'x',
            'tables' => [], 'key_id' => 'someotherkey0000',
        ]));
        try {
            $service->restore($foreign, 'potvms_never_created');
            $this->fail('A backup made with another key was restored.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('different APP_KEY', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $service->restore($foreign, 'bad-name; DROP DATABASE potvms');
    }

    /**
     * Review finding GAP FR12 §5.15 (uploaded documents and certificate PDFs were not backed
     * up): the backup-files job archives storage/documents and storage/certificates into an
     * encrypted, verified archive with a per-file manifest, is audited as cron.run, and skips
     * while the newest file backup is recent. The restore round trip is covered by
     * tests/Integration/FileBackupTest.
     */
    public function testFilesBackupJobArchivesDocumentsAndCertificatesAndIsAudited(): void
    {
        $container = $this->cliContainer();
        mkdir($this->tmp . '/documents/2026/09', 0700, true);
        mkdir($this->tmp . '/certificates/2026', 0700, true);
        file_put_contents($this->tmp . '/documents/2026/09/lease.pdf', '%PDF-1.4 lease');
        file_put_contents($this->tmp . '/certificates/2026/POR-2026-JOB001.pdf', '%PDF-1.4 certificate');
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertInstanceOf(BackupFilesJob::class, $jobs['backup-files'] ?? null);

        [$ok, $summary] = $runner->run($jobs['backup-files']);

        $this->assertTrue($ok, $summary);
        $this->assertMatchesRegularExpression('/^file backup potvms-files-\d{8}-\d{6}\.tar\.gz\.enc \(2 file\(s\), .* verified\) in /', $summary);
        $archives = glob($this->tmp . '/backups/potvms-files-*.tar.gz.enc') ?: [];
        $this->assertCount(1, $archives);
        $manifest = json_decode((string) file_get_contents(BackupService::manifestPath($archives[0])), true);
        $this->assertSame(BackupService::FILES_FORMAT, $manifest['format']);
        $this->assertSame(hash('sha256', '%PDF-1.4 lease'), $manifest['files']['documents/2026/09/lease.pdf']['sha256']);
        $this->assertSame(hash('sha256', '%PDF-1.4 certificate'), $manifest['files']['certificates/2026/POR-2026-JOB001.pdf']['sha256']);
        $this->assertSame([], glob($this->tmp . '/backups/*.sql.gz.enc') ?: [], 'the file job does not take a database backup');
        $this->assertAudited('cron.run', 'success', 'backup-files');

        [, $again] = $runner->run($jobs['backup-files']);
        $this->assertStringStartsWith('skipped: latest file backup potvms-files-', $again);
        $this->assertSame(2, $this->auditCount('cron.run'));
        $service = $container->get(BackupService::class);
        $this->assertSame(2, $service->latestBackup($this->tmp . '/backups', BackupService::KIND_FILES)['files'] ?? null);
        $this->assertNull($service->latestBackup($this->tmp . '/backups'), 'a file archive is not a database backup');
    }

    public function testPruneOfFileBackupsKeepsTheNewestAndLeavesDatabaseBackupsAlone(): void
    {
        $service = $this->cliContainer()->get(BackupService::class);
        $now = new \DateTimeImmutable('2026-09-24 02:00:00');
        $dir = $this->tmp . '/prune-files';
        mkdir($dir);
        foreach ([30, 20, 1] as $days) {
            $at = $now->modify("-{$days} days");
            $this->fakeBackup($dir, $at);
            $base = $dir . '/potvms-files-' . $at->format('Ymd-His');
            file_put_contents($base . '.tar.gz.enc', BackupService::FILES_FORMAT . "\n");
            file_put_contents($base . '.manifest.json', (string) json_encode(['verified' => true, 'file_count' => 3]));
        }

        $this->assertSame(2, $service->prune($dir, 14, $now, BackupService::KIND_FILES));

        $this->assertSame(['potvms-files-20260923-020000.tar.gz.enc'], array_map('basename', glob($dir . '/potvms-files-*.enc') ?: []));
        $this->assertFileDoesNotExist($dir . '/potvms-files-20260825-020000.manifest.json');
        $this->assertCount(3, glob($dir . '/potvms-2*.sql.gz.enc') ?: [], 'database backups are pruned by their own job');
        $this->assertCount(3, glob($dir . '/potvms-2*.manifest.json') ?: []);
    }

    private function fakeBackup(string $dir, \DateTimeImmutable $at): void
    {
        $base = $dir . '/potvms-' . $at->format('Ymd-His');
        file_put_contents($base . '.sql.gz.enc', BackupService::FORMAT . "\n");
        file_put_contents($base . '.manifest.json', (string) json_encode(['verified' => true, 'table_count' => 26, 'total_rows' => 100]));
    }
}
