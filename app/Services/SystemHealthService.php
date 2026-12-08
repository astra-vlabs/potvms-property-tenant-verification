<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Storage;
use App\Database\MigrationRunner;
use App\Jobs\Job;
use App\Repositories\AdminStatsRepository;
use App\Services\Dashboards\RelativeTime;
use App\Services\Guards\PlatformGuard;

/**
 * The platform administrator's system health view (§5.14): database version and size, migration
 * status, encryption key check, latest backups, the last scheduled-job runs and the space the private
 * storage uses. Everything here is technical metadata — no personal data. (The dashboard is
 * App\Services\Dashboards\AdminDashboardService.)
 */
final class SystemHealthService
{
    /**
     * Database backups run daily (§10 Reliability; BackupDatabaseJob skips a run while the newest dump
     * is younger than BackupService::MIN_INTERVAL_HOURS): a newest dump older than a day is overdue.
     */
    public const BACKUP_DUE_HOURS = 24;

    /**
     * `php bin/cron.php all` runs every 15 minutes (docs/operations.md §3) and audits every job it runs:
     * a job with no run for a day means the schedule has stopped.
     */
    public const JOB_STALE_HOURS = 24;

    /**
     * The storage volume is getting full from DISK_WARNING_PERCENT used, and nearly full from
     * DISK_CRITICAL_PERCENT: uploads, certificate PDFs and the daily backups all need room to land.
     */
    public const DISK_WARNING_PERCENT = 80;
    public const DISK_CRITICAL_PERCENT = 90;

    /** Storage areas reported by size: storage/<directory> => label. Backups use the configured directory. */
    private const STORAGE_AREAS = [
        'documents' => 'Uploaded documents',
        'certificates' => 'Certificate PDFs',
        'backups' => 'Backups',
        'logs' => 'Logs',
    ];

    public function __construct(
        private readonly AdminStatsRepository $stats,
        private readonly PlatformGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Config $config,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly BackupService $backups,
        private readonly Storage $storage,
    ) {
    }

    /**
     * System health checks. Audited as system.health.view.
     *
     * @return array<string, mixed>
     */
    public function health(AuthUser $admin): array
    {
        $this->guard->authorize($admin, 'system.view', []);

        return $this->db->transaction(function (): array {
            $now = $this->db->now();
            $jobs = $this->jobRuns($now);
            $size = $this->stats->databaseSize();

            $result = [
                'database_version' => $this->stats->databaseVersion(),
                'php_version' => PHP_VERSION,
                'environment' => (string) $this->config->get('app.env', ''),
                'debug' => (bool) $this->config->get('app.debug', false),
                'migrations' => $this->migrations(),
                'encryption' => $this->encryptionCheck(),
                // The newest encrypted dump and its manifest summary (verified flag, row counts);
                // the manifest JSON next to it is never reported as the backup itself.
                'backup' => $this->backups->latestBackup(),
                'files_backup' => $this->backups->latestBackup(null, BackupService::KIND_FILES),
                'backups_kept' => count($this->backups->backupPaths()),
                'backup_keep_days' => (int) $this->config->get('backup.keep_days', 14),
                'jobs' => $jobs,
                'database' => ['bytes' => $size['bytes'], 'tables' => $size['tables'], 'largest' => $this->stats->largestTables(6)],
                'storage' => $this->storageUse(),
                'checked_at' => $now,
            ];
            $result['checks'] = $this->checks($result);
            $result['capacity'] = $this->capacity($result);

            $pending = count(array_filter($result['migrations']['files'], static fn (string $s): bool => $s !== 'applied'));
            $this->audit->record('system.health.view', context: [
                'pending_migrations' => $pending,
                'encryption_ok' => $result['encryption']['ok'],
                'backup_found' => $result['backup'] !== null,
                'backup_verified' => $result['backup']['verified'] ?? false,
            ]);

            return $result;
        });
    }

    /**
     * The checks the page leads with, in a fixed order: each passes or says, in a word, what is wrong.
     *
     * @param array<string, mixed> $health
     * @return list<array{key: string, label: string, icon: string, ok: bool, state: string, hint: string, title: string, why: string}>
     */
    private function checks(array $health): array
    {
        $migrations = $health['migrations'];
        $pending = count(array_filter($migrations['files'], static fn (string $s): bool => $s !== 'applied'));
        $checks = [];
        $checks[] = [
            'key' => 'migrations',
            'label' => 'Database migrations',
            'icon' => 'layers',
            'ok' => $migrations['ok'],
            'state' => $migrations['ok'] ? 'Passing' : ($migrations['error'] !== null ? 'Unavailable' : $pending . ' pending'),
            'hint' => match (true) {
                $migrations['error'] !== null => (string) $migrations['error'],
                $pending === 0 => 'All ' . count($migrations['files']) . ' migrations applied',
                default => $pending . ' of ' . count($migrations['files']) . ' migrations pending or edited',
            },
            'title' => $migrations['error'] !== null ? 'Migration status is unavailable.'
                : ($pending === 1 ? '1 migration is pending or edited.' : $pending . ' migrations are pending or edited.'),
            'why' => 'The code expects the schema the migrations build: run php database/migrate.php, and never edit an applied migration.',
        ];
        $checks[] = [
            'key' => 'encryption',
            'label' => 'Field encryption',
            'icon' => 'lock',
            'ok' => $health['encryption']['ok'],
            'state' => $health['encryption']['ok'] ? 'Passing' : 'Failed',
            'hint' => $health['encryption']['ok'] ? 'Key and lookup pepper loaded; round trip succeeded' : (string) $health['encryption']['message'],
            'title' => 'Field encryption failed its round trip.',
            'why' => 'Personal data cannot be read or written without the key: check APP_KEY and HASH_PEPPER in config/env.php.',
        ];
        foreach (['backup' => 'Database backup', 'files_backup' => 'Document backup'] as $key => $label) {
            /** @var array{created_at: string, age_hours: float, verified: bool}|null $backup */
            $backup = $health[$key];
            $overdue = $backup !== null && $backup['age_hours'] > self::BACKUP_DUE_HOURS;
            $checks[] = [
                'key' => $key,
                'label' => $label,
                'icon' => $key === 'backup' ? 'shield-check' : 'folder',
                'ok' => $backup !== null && $backup['verified'] && !$overdue,
                'state' => match (true) {
                    $backup === null => 'None found',
                    !$backup['verified'] => 'Not verified',
                    $overdue => 'Overdue',
                    default => 'Passing',
                },
                'hint' => $backup === null
                    ? ($key === 'backup'
                        ? 'No encrypted database dump in the backup directory'
                        : 'No encrypted archive of documents and certificates')
                    : 'Newest taken ' . lcfirst(RelativeTime::ago($backup['created_at'], new \DateTimeImmutable((string) $health['checked_at'])))
                        . ($backup['verified'] ? ', verified after writing' : ', not verified'),
                'title' => match (true) {
                    $backup === null => 'No ' . strtolower($label) . ' has been taken.',
                    !$backup['verified'] => 'The newest ' . strtolower($label) . ' is not verified.',
                    default => 'The newest ' . strtolower($label) . ' is more than a day old.',
                },
                'why' => 'Backups run daily and are verified after writing (docs/backup-restore.md): check the '
                    . ($key === 'backup' ? 'backup-database' : 'backup-files') . ' job.',
            ];
        }
        $failed = count(array_filter($health['jobs'], static fn (array $j): bool => $j['state'] === 'failed'));
        $never = count(array_filter($health['jobs'], static fn (array $j): bool => $j['state'] === 'never'));
        $stale = count(array_filter($health['jobs'], static fn (array $j): bool => $j['state'] === 'stale'));
        $installed = count(array_filter($health['jobs'], static fn (array $j): bool => $j['installed']));
        $checks[] = [
            'key' => 'jobs',
            'label' => 'Scheduled jobs',
            'icon' => 'clock',
            'ok' => $failed === 0 && $never === 0 && $stale === 0,
            'state' => match (true) {
                $failed > 0 => $failed . ' failed',
                $never === $installed && $installed > 0 => 'Never run',
                $never > 0 => $never . ' never run',
                $stale > 0 => $stale . ' stale',
                default => 'Passing',
            },
            'hint' => match (true) {
                $failed > 0 => 'The last run of ' . $failed . ($failed === 1 ? ' job' : ' jobs') . ' failed',
                $never === $installed && $installed > 0 => 'No job has run: start bin/cron.php and the worker',
                $never > 0 => $never . ' of ' . $installed . ' jobs have never run',
                $stale > 0 => $stale . ($stale === 1 ? ' job has' : ' jobs have') . ' not run for over a day',
                default => 'Every job ran in the last day',
            },
            'title' => match (true) {
                $failed > 0 => $failed === 1 ? '1 scheduled job failed on its last run.' : $failed . ' scheduled jobs failed on their last run.',
                $never === $installed => 'No scheduled job has run yet.',
                $never > 0 => $never === 1 ? '1 scheduled job has never run.' : $never . ' scheduled jobs have never run.',
                default => $stale === 1 ? '1 scheduled job has not run for a day.' : $stale . ' scheduled jobs have not run for a day.',
            },
            'why' => 'Certificates and investigative grants expire, notices go out and backups are taken only when the jobs run: '
                . 'schedule php bin/cron.php all every 15 minutes and keep php bin/worker.php running.',
        ];
        if ($health['environment'] === 'production' && $health['debug']) {
            $checks[] = [
                'key' => 'debug',
                'label' => 'Debug mode',
                'icon' => 'alert-triangle',
                'ok' => false,
                'state' => 'On',
                'hint' => 'Debug output must be off in production',
                'title' => 'Debug mode is on in production.',
                'why' => 'Error pages would show internal details: set APP_DEBUG to false.',
            ];
        }

        return $checks;
    }

    /**
     * How full the storage volume is, whether the job schedule is keeping up, how many database dumps
     * are kept and how old the newest one is. Disk and jobs carry the status the capacity panel draws:
     * a severity only where there is a rule behind it (the disk thresholds above, JOB_STALE_HOURS),
     * never a colour on its own. Backups kept is a count, not a fill level: the retention period is a
     * cap on age, so one fresh dump is healthy.
     *
     * @param array<string, mixed> $health
     * @return array{disk: array{used: float, total: float, free: float, percent: float, status: string|null, label: string|null}|null,
     *     jobs: array{ran: int, installed: int, status: string, label: string},
     *     backups: array{kept: int, keep_days: int},
     *     age: array{value: int, unit: string, overdue: bool}|null}
     */
    private function capacity(array $health): array
    {
        $disk = null;
        if ($health['storage']['disk'] !== null) {
            ['free' => $free, 'total' => $total] = $health['storage']['disk'];
            $percent = ($total - $free) / $total * 100;
            [$status, $label] = match (true) {
                $percent >= self::DISK_CRITICAL_PERCENT => ['critical', 'Nearly full'],
                $percent >= self::DISK_WARNING_PERCENT => ['warning', 'Getting full'],
                default => [null, null],
            };
            $disk = ['used' => $total - $free, 'total' => $total, 'free' => $free, 'percent' => $percent, 'status' => $status, 'label' => $label];
        }

        $installed = array_values(array_filter($health['jobs'], static fn (array $j): bool => $j['installed']));
        $ran = count(array_filter($installed, static fn (array $j): bool => $j['state'] === 'ok'));
        $failed = count(array_filter($installed, static fn (array $j): bool => $j['state'] === 'failed'));
        [$status, $label] = match (true) {
            $installed === [] => ['good', 'No jobs installed'],
            $failed > 0 => ['critical', $failed === 1 ? '1 failed' : $failed . ' failed'],
            $ran === 0 => ['critical', 'Not running'],
            $ran < count($installed) => ['warning', 'Behind'],
            default => ['good', 'On schedule'],
        };

        return [
            'disk' => $disk,
            'jobs' => ['ran' => $ran, 'installed' => count($installed), 'status' => $status, 'label' => $label],
            'backups' => ['kept' => (int) $health['backups_kept'], 'keep_days' => (int) $health['backup_keep_days']],
            'age' => $health['backup'] !== null ? self::backupAge((float) $health['backup']['age_hours']) : null,
        ];
    }

    /**
     * The newest dump's age as a figure and unit that never contradicts the overdue check: minutes
     * under an hour, whole hours under a day, hours rounded UP from a day to three (a 24.6-hour-old dump
     * reads "25 h", never a rounded-down "24 h" beside "more than a day old"), then whole days.
     *
     * @return array{value: int, unit: string, overdue: bool}
     */
    public static function backupAge(float $hours): array
    {
        $hours = max(0.0, $hours);
        [$value, $unit] = match (true) {
            $hours < 1 => [(int) floor($hours * 60), 'min'],
            $hours < self::BACKUP_DUE_HOURS => [(int) floor($hours), 'h'],
            $hours < 72 => [(int) ceil($hours), 'h'],
            default => [(int) floor($hours / 24), 'days'],
        };

        return ['value' => $value, 'unit' => $unit, 'overdue' => $hours > self::BACKUP_DUE_HOURS];
    }

    /**
     * Every installed job with its last run (from the cron.run audit trail), how long ago that was and
     * its state: ok, failed (last run failed), stale (no run for JOB_STALE_HOURS) or never.
     *
     * @return list<array<string, mixed>>
     */
    private function jobRuns(string $now): array
    {
        $cron = [];
        foreach ($this->stats->latestCronRuns() as $run) {
            $context = json_decode((string) ($run['context'] ?? ''), true);
            $cron[$run['job']] = [
                'outcome' => $run['outcome'],
                'at' => $run['created_at'],
                'summary' => is_array($context) ? (string) ($context['summary'] ?? $context['error'] ?? '') : '',
            ];
        }
        $at = new \DateTimeImmutable($now);
        $describe = static function (string $name, string $description, ?array $last, bool $installed) use ($at): array {
            $state = 'never';
            $ago = null;
            if ($last !== null) {
                $then = new \DateTimeImmutable(substr((string) $last['at'], 0, 19));
                $ago = RelativeTime::ago($then->format('Y-m-d H:i:s'), $at);
                $state = match (true) {
                    $last['outcome'] !== 'success' => 'failed',
                    $at->getTimestamp() - $then->getTimestamp() > self::JOB_STALE_HOURS * 3600 => 'stale',
                    default => 'ok',
                };
            }

            return ['name' => $name, 'description' => $description, 'last' => $last, 'ago' => $ago, 'state' => $state, 'installed' => $installed];
        };
        $jobs = [];
        foreach ($this->jobs() as $name => $description) {
            $jobs[] = $describe($name, $description, $cron[$name] ?? null, true);
            unset($cron[$name]);
        }
        foreach ($cron as $name => $last) {
            $jobs[] = $describe($name, 'No longer installed', $last, false);
        }

        return $jobs;
    }

    /**
     * Bytes and file count of each private storage area, and the free and total space of the volume
     * that holds storage/ (null when the platform does not report it).
     *
     * @return array{areas: list<array{key: string, label: string, bytes: int, files: int}>, disk: array{free: float, total: float}|null}
     */
    private function storageUse(): array
    {
        $areas = [];
        foreach (self::STORAGE_AREAS as $key => $label) {
            $directory = $key === 'backups' ? $this->backups->directory() : $this->storage->path($key);
            [$bytes, $files] = self::directorySize($directory);
            $areas[] = ['key' => $key, 'label' => $label, 'bytes' => $bytes, 'files' => $files];
        }
        $root = dirname($this->storage->path('documents'));
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);

        return [
            'areas' => $areas,
            'disk' => $free !== false && $total !== false && $total > 0 ? ['free' => (float) $free, 'total' => (float) $total] : null,
        ];
    }

    /**
     * @return array{0: int, 1: int} bytes, files
     */
    private static function directorySize(string $directory): array
    {
        if (!is_dir($directory)) {
            return [0, 0];
        }
        $bytes = 0;
        $files = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && !str_starts_with($file->getFilename(), '.')) {
                    $bytes += (int) $file->getSize();
                    $files++;
                }
            }
        } catch (\Throwable) {
            // An unreadable directory reports what was counted so far.
        }

        return [$bytes, $files];
    }

    /**
     * Migration status through a separate connection: MigrationRunner may run DDL (creating
     * its tracking table), which would implicitly commit the request's open transaction.
     *
     * @return array{ok: bool, files: array<string, string>, error: string|null}
     */
    private function migrations(): array
    {
        try {
            /** @var array{host: string, port: int, name: string, user: string, password: string} $dbConfig */
            $dbConfig = $this->config->require('database');
            $runner = new MigrationRunner(MigrationRunner::connect($dbConfig), dirname(__DIR__, 2) . '/database/migrations');
            $files = $runner->status();

            return ['ok' => !in_array('pending', $files, true) && !in_array('EDITED', $files, true), 'files' => $files, 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'files' => [], 'error' => 'Migration status unavailable (' . $e::class . ').'];
        }
    }

    /**
     * Encryption key and hash pepper are loaded and work (round trip), without showing either.
     *
     * @return array{ok: bool, message: string}
     */
    private function encryptionCheck(): array
    {
        try {
            $probe = 'health-' . Hasher::randomCode(8);
            $ok = $this->crypto->decrypt($this->crypto->encrypt($probe)) === $probe
                && strlen($this->hasher->lookup($probe, Hasher::KIND_GENERIC)) === 64;

            return ['ok' => $ok, 'message' => $ok ? 'Field encryption key and lookup pepper loaded; round trip succeeded.' : 'Round trip failed.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Encryption check failed (' . $e::class . ').'];
        }
    }

    /**
     * Installed scheduled jobs (name => description), discovered like bin/cron.php does.
     * Only name() and description() are called, so the jobs are not constructed with their
     * dependencies.
     *
     * @return array<string, string>
     */
    private function jobs(): array
    {
        $jobs = [];
        foreach (glob(dirname(__DIR__) . '/Jobs/*Job.php') ?: [] as $file) {
            $class = 'App\\Jobs\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, Job::class)) {
                continue;
            }
            try {
                $job = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                $jobs[$job->name()] = $job->description();
            } catch (\Throwable) {
                continue;
            }
        }
        ksort($jobs);

        return $jobs;
    }
}
