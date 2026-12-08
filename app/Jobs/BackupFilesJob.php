<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\BackupService;

/**
 * Scheduled encrypted backup of the uploaded documents and certificate PDFs (FR12, POTVMS.md
 * §5.15, §8.5). These files are not in the database, so the database backup does not cover
 * them: storage/documents and storage/certificates → tar → gzip → AES-256-GCM →
 * storage/backups/potvms-files-*.tar.gz.enc, with a per-file SHA-256 manifest, verified after
 * writing; then old file backups are pruned (config backup.keep_days). The run is audited as
 * cron.run by the JobRunner.
 *
 * Like BackupDatabaseJob, the job skips when the newest file backup is younger than
 * BackupService::MIN_INTERVAL_HOURS (daily); BACKUP_FORCE=1 takes one regardless:
 * `BACKUP_FORCE=1 php bin/cron.php backup-files`.
 */
final class BackupFilesJob implements Job
{
    public function __construct(private readonly BackupService $backups)
    {
    }

    /**
     * CLI name of the job.
     */
    public function name(): string
    {
        return 'backup-files';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Encrypted, verified archive of storage/documents and storage/certificates (daily) and pruning of old archives';
    }

    /**
     * Take the file backup (unless one is recent) and prune. Returns a PII-free summary.
     */
    public function run(): string
    {
        $latest = $this->backups->latestBackup(kind: BackupService::KIND_FILES);
        $force = in_array(strtolower((string) getenv('BACKUP_FORCE')), ['1', 'true', 'yes'], true);
        if (!$force && $latest !== null && $latest['age_hours'] < BackupService::MIN_INTERVAL_HOURS) {
            return sprintf('skipped: latest file backup %s is %.1f h old', $latest['file'], $latest['age_hours']);
        }

        $backup = $this->backups->backupFiles();
        $pruned = $this->backups->prune(kind: BackupService::KIND_FILES);

        return sprintf(
            'file backup %s (%d file(s), %s KB of documents and certificates, %s KB encrypted, sha256 %s…, verified) in %.1f s; '
                . 'pruned %d old file backup(s)',
            basename($backup['file']),
            $backup['files'],
            number_format($backup['total_bytes'] / 1024, 1),
            number_format($backup['bytes'] / 1024, 1),
            substr($backup['sha256'], 0, 12),
            $backup['seconds'],
            $pruned,
        );
    }
}
