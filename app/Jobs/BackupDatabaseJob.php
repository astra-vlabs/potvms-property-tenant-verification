<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\BackupService;

/**
 * Scheduled encrypted database backup (FR12, POTVMS.md §5.15, §8.5): mysqldump → gzip →
 * AES-256-GCM → storage/backups, verified after writing, then old backups are pruned
 * (config backup.keep_days). The run is audited as cron.run by the JobRunner.
 *
 * [Decision] bin/cron.php `all` may run every 15 minutes, so the job skips when the newest
 * backup is younger than BackupService::MIN_INTERVAL_HOURS (daily backups, §10 Reliability).
 * Set the environment variable BACKUP_FORCE=1 to take a backup regardless (e.g. before an
 * upgrade): `BACKUP_FORCE=1 php bin/cron.php backup-database`.
 */
final class BackupDatabaseJob implements Job
{
    public function __construct(private readonly BackupService $backups)
    {
    }

    /**
     * CLI name of the job.
     */
    public function name(): string
    {
        return 'backup-database';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Encrypted, verified mysqldump backup to storage/backups (daily) and pruning of old backups';
    }

    /**
     * Take the backup (unless one is recent) and prune. Returns a PII-free summary.
     */
    public function run(): string
    {
        $latest = $this->backups->latestBackup();
        $force = in_array(strtolower((string) getenv('BACKUP_FORCE')), ['1', 'true', 'yes'], true);
        if (!$force && $latest !== null && $latest['age_hours'] < BackupService::MIN_INTERVAL_HOURS) {
            return sprintf('skipped: latest backup %s is %.1f h old', $latest['file'], $latest['age_hours']);
        }

        $backup = $this->backups->backup();
        $pruned = $this->backups->prune();

        return sprintf(
            'backup %s (%s KB, %d tables, %d rows, sha256 %s…, verified) in %.1f s; pruned %d old backup(s)',
            basename($backup['file']),
            number_format($backup['bytes'] / 1024, 1),
            $backup['tables'],
            $backup['rows'],
            substr($backup['sha256'], 0, 12),
            $backup['seconds'],
            $pruned,
        );
    }
}
