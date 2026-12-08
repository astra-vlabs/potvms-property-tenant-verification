<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Storage;
use App\Database\MigrationRunner;
use App\Repositories\ReportRepository;

/**
 * Encrypted database backups and verified restores (FR12, POTVMS.md §5.15, §8.5, TC10, TC17).
 *
 * Backup: `mysqldump --single-transaction --routines --triggers --hex-blob` of the configured
 * database is streamed (never written to disk in plaintext) through gzip and AES-256-GCM
 * (App\Core\Crypto) into storage/backups/potvms-<Ymd-His>.sql.gz.enc, with a JSON manifest
 * next to it (timestamp, SHA-256 of the encrypted file and of the SQL, per-table row counts
 * and sample keys counted from the dump itself, the applied migrations and a fingerprint of
 * the encryption key). The file is then decrypted and decompressed again to verify it.
 *
 * File format "POTVMS-BACKUP v1": a plain first line with the format name, then one line per
 * chunk, each `Crypto::encrypt(pack('NC', index, isLast) . gzipBytes)`. Every chunk is
 * authenticated by GCM and carries its sequence number and a last-chunk flag, so reordered,
 * dropped or truncated chunks are detected on restore.
 *
 * Key rotation (bin/rotate-keys.php): the manifest's key_id names the APP_KEY that encrypted a
 * backup. After a rotation the old key stays in APP_PREVIOUS_KEYS, so keyInstalled() still
 * accepts that key_id and the Crypto keyring still decrypts the chunks (v1 or v2 format).
 *
 * Credentials are passed to mysqldump/mysql through a temporary `--defaults-extra-file`
 * (created with 0600 permissions, deleted afterwards), never on the command line, and the
 * processes are started without a shell (proc_open with an argument array).
 *
 * File backups (the uploaded documents and certificate PDFs, which are not in the database):
 * storage/documents and storage/certificates are streamed as a POSIX ustar archive through the
 * same gzip + chunked AES-256-GCM scheme into storage/backups/potvms-files-<Ymd-His>.tar.gz.enc
 * (format "POTVMS-FILES v1"), with a manifest listing every file's size and SHA-256. The archive
 * is unpacked in memory again to verify it, and a restore checks every file against the
 * manifest before moving it into place.
 * [Decision] The tar is written as a stream by tarHeader()/archiveFile() rather than with
 * PharData, because PharData can only build an archive as a file on disk, which would leave a
 * plaintext copy of every uploaded identity document in the temp directory. The decrypted
 * stream is a standard .tar.gz (tar or PharData can read it).
 *
 * This is system-level work run from bin/cron.php and bin/restore.php (no web route, no
 * AuthUser). The scheduled backups are audited as cron.run by the JobRunner; restores are
 * audited as backup.restore and backup.restore_files.
 */
final class BackupService
{
    public const FORMAT = 'POTVMS-BACKUP v1';
    public const FILES_FORMAT = 'POTVMS-FILES v1';

    /** The first line newer MariaDB dump clients write, before the "-- MariaDB dump" header. */
    private const SANDBOX_LINE = '/*M!999999\- enable the sandbox mode */';

    /** Backup kinds: the database dump and the file archive of FILE_SOURCES. */
    public const KIND_DATABASE = 'database';
    public const KIND_FILES = 'files';

    /** Storage directories covered by the file backup (uploaded documents, certificate PDFs). */
    public const FILE_SOURCES = ['documents', 'certificates'];

    /** The scheduled job skips when the newest backup is younger than this (daily backups, §10). */
    public const MIN_INTERVAL_HOURS = 20;

    /** File name prefix, suffix and pattern (group 1 = timestamp) per backup kind. */
    private const NAMES = [
        self::KIND_DATABASE => ['potvms-', '.sql.gz.enc', '/^potvms-(\d{8}-\d{6})(?:-\d+)?\.sql\.gz\.enc$/'],
        self::KIND_FILES => ['potvms-files-', '.tar.gz.enc', '/^potvms-files-(\d{8}-\d{6})(?:-\d+)?\.tar\.gz\.enc$/'],
    ];
    private const CHUNK_BYTES = 4194304;
    private const READ_BYTES = 1048576;
    private const MAX_SAMPLE_KEY_LENGTH = 64;
    private const TAR_BLOCK = 512;

    public function __construct(
        private readonly Config $config,
        private readonly Crypto $crypto,
        private readonly Database $db,
        private readonly ReportRepository $reports,
        private readonly Audit $audit,
        private readonly Storage $storage,
    ) {
    }

    /**
     * Take an encrypted, verified backup of the configured database.
     *
     * @param string|null $directory target directory (default: config backup.directory)
     * @return array{file: string, manifest: string, bytes: int, sha256: string, tables: int, rows: int, seconds: float}
     * @throws \RuntimeException when mysqldump fails or the written file does not verify
     */
    public function backup(?string $directory = null): array
    {
        $started = microtime(true);
        $directory = $this->ensureDirectory($directory ?? $this->directory());
        $database = $this->databaseConfig();
        $file = $this->freeFileName($directory, self::KIND_DATABASE);
        $partial = $file . '.part';

        $optionFile = $this->optionFile($database);
        $errorFile = $this->tempFile('pvbe');
        try {
            $process = proc_open(
                [
                    (string) $this->config->get('backup.mysqldump', 'mysqldump'),
                    '--defaults-extra-file=' . $optionFile,
                    '--single-transaction',
                    '--routines',
                    '--triggers',
                    '--hex-blob',
                    '--no-tablespaces',
                    '--default-character-set=utf8mb4',
                    (string) $database['name'],
                ],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Could not start mysqldump; check backup.mysqldump (MYSQLDUMP_PATH).');
            }
            fclose($pipes[0]);
            try {
                $dump = $this->writeEncrypted($pipes[1], $partial);
            } finally {
                fclose($pipes[1]);
                $exitCode = proc_close($process);
            }
            if ($exitCode !== 0) {
                throw new \RuntimeException('mysqldump failed (exit ' . $exitCode . '): ' . $this->firstLine($errorFile));
            }
            if (!$dump['header_ok'] || !$dump['footer_ok']) {
                throw new \RuntimeException('mysqldump output is incomplete (missing dump header or "Dump completed" footer).');
            }
            if (!rename($partial, $file)) {
                throw new \RuntimeException('Could not finalise the backup file.');
            }
        } catch (\Throwable $e) {
            @unlink($partial);
            throw $e;
        } finally {
            @unlink($optionFile);
            @unlink($errorFile);
        }

        try {
            $verified = $this->verify($file);
            if (!hash_equals($dump['sql_sha256'], $verified['sql_sha256'])) {
                throw new \RuntimeException('Backup verification failed: decrypted content differs from the dump.');
            }
        } catch (\Throwable $e) {
            @unlink($file);
            throw $e;
        }

        $sha256 = (string) hash_file('sha256', $file);
        $manifest = [
            'format' => self::FORMAT,
            'file' => basename($file),
            'created_at' => date('c'),
            'database' => (string) $database['name'],
            'server_version' => $this->reports->serverVersion(),
            'bytes' => (int) filesize($file),
            'sha256' => $sha256,
            'sql_bytes' => $dump['sql_bytes'],
            'sql_sha256' => $dump['sql_sha256'],
            'chunks' => $dump['chunks'],
            'key_id' => $this->keyId(),
            'tables' => $dump['tables'],
            'table_count' => count($dump['tables']),
            'total_rows' => array_sum(array_column($dump['tables'], 'rows')),
            'triggers' => $dump['triggers'],
            'migrations' => $this->reports->appliedMigrations(),
            'verified' => true,
            'duration_seconds' => round(microtime(true) - $started, 2),
        ];
        $manifestFile = self::manifestPath($file);
        $this->writeFile($manifestFile, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'file' => $file,
            'manifest' => $manifestFile,
            'bytes' => $manifest['bytes'],
            'sha256' => $sha256,
            'tables' => $manifest['table_count'],
            'rows' => $manifest['total_rows'],
            'seconds' => $manifest['duration_seconds'],
        ];
    }

    /**
     * Decrypt and decompress a backup without restoring it, checking the chunk sequence, the
     * GCM tags, the dump header and the "Dump completed" footer.
     *
     * @return array{sql_sha256: string, sql_bytes: int, chunks: int}
     * @throws \RuntimeException when the file is corrupt, truncated, tampered with or uses another key
     */
    public function verify(string $file): array
    {
        $head = '';
        $tail = '';
        $result = $this->decryptStream($file, static function (string $sql) use (&$head, &$tail): void {
            if (strlen($head) < 128) {
                $head .= substr($sql, 0, 128 - strlen($head));
            }
            $tail = substr($tail . $sql, -512);
        });
        if (!self::isDumpHeader($head)) {
            throw new \RuntimeException('Backup verification failed: the SQL does not start with a mysqldump header.');
        }
        if (!str_contains($tail, '-- Dump completed')) {
            throw new \RuntimeException('Backup verification failed: the SQL is truncated (no "Dump completed" footer).');
        }

        return ['sql_sha256' => $result['sha256'], 'sql_bytes' => $result['bytes'], 'chunks' => $result['chunks']];
    }

    /**
     * Restore a backup into the named database and verify it against the manifest: every
     * table's row count must equal the manifest and the sample keys must exist (§5.15
     * restore verification).
     *
     * Refuses (without $force) to restore over the live configured database or into a
     * database that already contains tables. The restore is audited as backup.restore in the
     * configured database.
     *
     * @param callable(string): void|null $progress receives human-readable progress lines
     * @return array{
     *     ok: bool, database: string, file: string,
     *     tables: list<array{table: string, expected: int, actual: int|null, samples: bool, ok: bool}>,
     *     extra_tables: list<string>, missing_triggers: list<string>, expected_rows: int, restored_rows: int,
     *     timings: array<string, float>
     * }
     * @throws \RuntimeException when the backup cannot be read or the restore is refused or fails
     */
    public function restore(string $file, string $database, bool $force = false, ?callable $progress = null): array
    {
        $say = $progress ?? static function (string $line): void {
        };
        $timings = [];
        $clock = microtime(true);
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            throw new \RuntimeException('Invalid database name (letters, digits and underscore only).');
        }
        if (!is_file($file)) {
            throw new \RuntimeException('Backup file not found.');
        }
        $manifest = $this->readManifest($file);
        if (!hash_equals((string) $manifest['sha256'], (string) hash_file('sha256', $file))) {
            throw new \RuntimeException('The backup file does not match its manifest checksum (corrupt or tampered). Restore refused.');
        }
        $this->assertKeyInstalled($manifest);

        $live = $this->databaseConfig();
        $target = ['name' => $database] + $live;
        if ($database === $live['name'] && !$force) {
            throw new \RuntimeException("Refusing to restore over the live database \"{$database}\" without --force.");
        }
        MigrationRunner::createDatabaseIfMissing($target);
        $targetDb = new Database($target);
        $targetReports = new ReportRepository($targetDb);
        $existing = $targetReports->tableNames();
        if ($existing !== [] && !$force) {
            throw new \RuntimeException("Database \"{$database}\" already contains " . count($existing) . ' table(s). Use --force to overwrite it.');
        }
        $timings['checks'] = round(microtime(true) - $clock, 2);
        $say('Checksum, key and target checks passed.');

        $clock = microtime(true);
        $this->runMysql($file, $target, (string) $manifest['sql_sha256']);
        $timings['restore'] = round(microtime(true) - $clock, 2);
        $say('SQL restored into ' . $database . ' in ' . $timings['restore'] . ' s.');

        $clock = microtime(true);
        $report = $this->verifyRestore($targetReports, $manifest);
        $timings['verification'] = round(microtime(true) - $clock, 2);
        $targetDb = null;

        $result = [
            'ok' => $report['ok'],
            'database' => $database,
            'file' => basename($file),
            'tables' => $report['tables'],
            'extra_tables' => $report['extra_tables'],
            'missing_triggers' => $report['missing_triggers'],
            'expected_rows' => (int) $manifest['total_rows'],
            'restored_rows' => $report['restored_rows'],
            'timings' => $timings,
        ];
        $this->auditRestore('backup.restore', 'restore', $result['ok'], [
            'file' => $result['file'],
            'target_database' => $result['database'],
            'tables' => count($result['tables']),
            'expected_rows' => $result['expected_rows'],
            'restored_rows' => $result['restored_rows'],
            'mismatches' => count(array_filter($result['tables'], static fn (array $t): bool => !$t['ok'])),
        ]);

        return $result;
    }

    /**
     * Take an encrypted, verified archive of the uploaded documents and certificate PDFs
     * (storage/documents and storage/certificates), with a manifest listing the file count, the
     * total size and every file's size and SHA-256. The archive is unpacked again in memory and
     * compared with what was read before the manifest is written; a failure deletes it.
     *
     * @param string|null $directory target directory (default: config backup.directory)
     * @return array{file: string, manifest: string, bytes: int, sha256: string, files: int, total_bytes: int, seconds: float}
     * @throws \RuntimeException when a file cannot be read or the written archive does not verify
     */
    public function backupFiles(?string $directory = null): array
    {
        $started = microtime(true);
        $directory = $this->ensureDirectory($directory ?? $this->directory());
        $file = $this->freeFileName($directory, self::KIND_FILES);
        $partial = $file . '.part';
        try {
            $archive = $this->writeArchive($this->filesUnder($this->storageRoot()), $partial);
            if (!rename($partial, $file)) {
                throw new \RuntimeException('Could not finalise the file backup.');
            }
        } catch (\Throwable $e) {
            @unlink($partial);
            throw $e;
        }

        try {
            $verified = $this->readArchive($file);
            if (!hash_equals($archive['tar_sha256'], $verified['tar_sha256']) || $verified['files'] !== $archive['files']) {
                throw new \RuntimeException('File backup verification failed: the decrypted archive differs from the files that were read.');
            }
        } catch (\Throwable $e) {
            @unlink($file);
            throw $e;
        }

        $sha256 = (string) hash_file('sha256', $file);
        $manifest = [
            'format' => self::FILES_FORMAT,
            'file' => basename($file),
            'created_at' => date('c'),
            'sources' => self::FILE_SOURCES,
            'bytes' => (int) filesize($file),
            'sha256' => $sha256,
            'tar_bytes' => $archive['tar_bytes'],
            'tar_sha256' => $archive['tar_sha256'],
            'chunks' => $archive['chunks'],
            'key_id' => $this->keyId(),
            'file_count' => count($archive['files']),
            'total_bytes' => array_sum(array_column($archive['files'], 'bytes')),
            'files' => $archive['files'],
            'verified' => true,
            'duration_seconds' => round(microtime(true) - $started, 2),
        ];
        $manifestFile = self::manifestPath($file);
        $this->writeFile($manifestFile, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'file' => $file,
            'manifest' => $manifestFile,
            'bytes' => $manifest['bytes'],
            'sha256' => $sha256,
            'files' => $manifest['file_count'],
            'total_bytes' => $manifest['total_bytes'],
            'seconds' => $manifest['duration_seconds'],
        ];
    }

    /**
     * Decrypt and unpack a file backup in memory without writing anything, checking the chunk
     * sequence, the GCM tags and the tar structure, and — when the manifest is next to it —
     * every file's size and SHA-256.
     *
     * @return array{tar_sha256: string, chunks: int, files: int, total_bytes: int, manifest_checked: bool}
     * @throws \RuntimeException when the archive is corrupt, truncated, tampered with or differs from its manifest
     */
    public function verifyFiles(string $file): array
    {
        $archive = $this->readArchive($file);
        $checked = is_file(self::manifestPath($file));
        if ($checked) {
            $manifest = $this->readManifest($file, self::FILES_FORMAT);
            $expected = self::manifestFiles($manifest);
            $differ = array_keys(array_diff_key($expected, $archive['files']) + array_diff_key($archive['files'], $expected));
            foreach (array_intersect_key($archive['files'], $expected) as $name => $entry) {
                if ($entry !== $expected[$name]) {
                    $differ[] = $name;
                }
            }
            if ($differ !== [] || !hash_equals((string) $manifest['tar_sha256'], $archive['tar_sha256'])) {
                throw new \RuntimeException('File backup verification failed: ' . count($differ) . ' file(s) differ from the manifest.');
            }
        }

        return [
            'tar_sha256' => $archive['tar_sha256'],
            'chunks' => $archive['chunks'],
            'files' => count($archive['files']),
            'total_bytes' => array_sum(array_column($archive['files'], 'bytes')),
            'manifest_checked' => $checked,
        ];
    }

    /**
     * Restore a file backup into $target, a storage root (documents/ and certificates/ are
     * created inside it), and verify every restored file's size and SHA-256 against the
     * manifest by reading it back from disk.
     *
     * Refuses (without $force) to restore into the live storage directory or into a target that
     * already holds files under documents/ or certificates/. Each file is unpacked to a .part
     * file and moved into place only when it matches the manifest, so a damaged archive never
     * replaces a good file. Files already in the target that the backup does not contain are
     * left alone and reported. The restore is audited as backup.restore_files.
     *
     * @param callable(string): void|null $progress receives human-readable progress lines
     * @return array{
     *     ok: bool, file: string, target: string, expected: int, restored: int, restored_bytes: int,
     *     sources: array<string, array{expected: int, restored: int}>,
     *     mismatched: list<string>, missing: list<string>, unexpected: list<string>, extra: list<string>,
     *     archive_ok: bool, timings: array<string, float>
     * }
     * @throws \RuntimeException when the archive cannot be read or the restore is refused
     */
    public function restoreFiles(string $file, string $target, bool $force = false, ?callable $progress = null): array
    {
        $say = $progress ?? static function (string $line): void {
        };
        $timings = [];
        $clock = microtime(true);
        if (!is_file($file)) {
            throw new \RuntimeException('Backup file not found.');
        }
        $manifest = $this->readManifest($file, self::FILES_FORMAT);
        if (!hash_equals((string) $manifest['sha256'], (string) hash_file('sha256', $file))) {
            throw new \RuntimeException('The backup file does not match its manifest checksum (corrupt or tampered). Restore refused.');
        }
        $this->assertKeyInstalled($manifest);
        $expected = self::manifestFiles($manifest);
        $target = rtrim(str_replace('\\', '/', trim($target)), '/');
        if ($target === '' || is_file($target)) {
            throw new \RuntimeException('The restore target must be a directory.');
        }
        if (self::samePath($target, $this->storageRoot()) && !$force) {
            throw new \RuntimeException('Refusing to restore over the live storage directory without --force.');
        }
        $existing = $this->filesUnder($target);
        if ($existing !== [] && !$force) {
            throw new \RuntimeException('The target already contains ' . count($existing)
                . ' file(s) under ' . implode('/ or ', self::FILE_SOURCES) . '/. Use --force to overwrite them.');
        }
        $this->ensureDirectory($target);
        $timings['checks'] = round(microtime(true) - $clock, 2);
        $say('Checksum, key and target checks passed.');

        $clock = microtime(true);
        $archive = $this->readArchive($file, $target, $expected);
        $archiveOk = hash_equals((string) $manifest['tar_sha256'], $archive['tar_sha256']);
        $timings['restore'] = round(microtime(true) - $clock, 2);
        $say(count($archive['written']) . ' file(s) unpacked into ' . $target . ' in ' . $timings['restore'] . ' s.');

        $clock = microtime(true);
        $written = array_flip($archive['written']);
        $sources = array_fill_keys(self::FILE_SOURCES, ['expected' => 0, 'restored' => 0]);
        $mismatched = [];
        $missing = [];
        $restoredBytes = 0;
        foreach ($expected as $name => $entry) {
            $source = (string) strstr($name, '/', true);
            $sources[$source]['expected']++;
            $path = $target . '/' . $name;
            clearstatcache(true, $path);
            if (!isset($archive['files'][$name])) {
                $missing[] = $name;
            } elseif (
                !isset($written[$name]) || !is_file($path) || filesize($path) !== $entry['bytes']
                || !hash_equals($entry['sha256'], (string) hash_file('sha256', $path))
            ) {
                $mismatched[] = $name;
            } else {
                $sources[$source]['restored']++;
                $restoredBytes += $entry['bytes'];
            }
        }
        $unexpected = array_keys(array_diff_key($archive['files'], $expected));
        $extra = array_keys(array_diff_key($this->filesUnder($target), $expected));
        $timings['verification'] = round(microtime(true) - $clock, 2);

        $restored = array_sum(array_column($sources, 'restored'));
        $result = [
            'ok' => $archiveOk && $mismatched === [] && $missing === [] && $unexpected === [] && $restored === count($expected),
            'file' => basename($file),
            'target' => $target,
            'expected' => count($expected),
            'restored' => $restored,
            'restored_bytes' => $restoredBytes,
            'sources' => $sources,
            'mismatched' => $mismatched,
            'missing' => $missing,
            'unexpected' => $unexpected,
            'extra' => $extra,
            'archive_ok' => $archiveOk,
            'timings' => $timings,
        ];
        $this->auditRestore('backup.restore_files', 'restore-files', $result['ok'], [
            'file' => $result['file'],
            'target' => $target,
            'expected_files' => $result['expected'],
            'restored_files' => $restored,
            'mismatches' => count($mismatched) + count($unexpected),
            'missing' => count($missing),
        ]);

        return $result;
    }

    /**
     * Delete backups (and their manifests) of one kind older than the retention period. The
     * newest backup is always kept, whatever its age, and stale partial files older than a day
     * are removed.
     *
     * @param string $kind KIND_DATABASE or KIND_FILES
     * @return int number of backups deleted
     */
    public function prune(
        ?string $directory = null,
        ?int $keepDays = null,
        ?\DateTimeImmutable $now = null,
        string $kind = self::KIND_DATABASE,
    ): int {
        $directory ??= $this->directory();
        $keepDays ??= (int) $this->config->get('backup.keep_days', 14);
        $now ??= new \DateTimeImmutable();
        $cutoff = $now->modify('-' . max(1, $keepDays) . ' days');
        $backups = $this->listBackups($directory, $kind);
        array_pop($backups); // never delete the newest backup
        $deleted = 0;
        foreach ($backups as $backup) {
            if ($backup['created_at'] < $cutoff) {
                @unlink($backup['path']);
                @unlink(self::manifestPath($backup['path']));
                $deleted++;
            }
        }
        foreach (glob($directory . '/*.part') ?: [] as $partial) {
            if (filemtime($partial) < $now->getTimestamp() - 86400) {
                @unlink($partial);
            }
        }

        return $deleted;
    }

    /**
     * The newest backup of one kind and its manifest summary, or null.
     *
     * @param string $kind KIND_DATABASE or KIND_FILES
     * @return array{
     *     file: string, path: string, created_at: string, age_hours: float, bytes: int, verified: bool,
     *     tables: int|null, rows: int|null, files: int|null
     * }|null
     */
    public function latestBackup(?string $directory = null, string $kind = self::KIND_DATABASE): ?array
    {
        $backups = $this->listBackups($directory ?? $this->directory(), $kind);
        $latest = end($backups);
        if ($latest === false) {
            return null;
        }
        $manifest = null;
        $manifestPath = self::manifestPath($latest['path']);
        if (is_file($manifestPath)) {
            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            $manifest = is_array($decoded) ? $decoded : null;
        }

        return [
            'file' => basename($latest['path']),
            'path' => $latest['path'],
            'created_at' => $latest['created_at']->format('Y-m-d H:i:s'),
            'age_hours' => round((time() - $latest['created_at']->getTimestamp()) / 3600, 1),
            'bytes' => (int) filesize($latest['path']),
            'verified' => (bool) ($manifest['verified'] ?? false),
            'tables' => isset($manifest['table_count']) ? (int) $manifest['table_count'] : null,
            'rows' => isset($manifest['total_rows']) ? (int) $manifest['total_rows'] : null,
            'files' => isset($manifest['file_count']) ? (int) $manifest['file_count'] : null,
        ];
    }

    /**
     * Backup files of one kind in a directory, oldest first (for bin/restore.php --list).
     *
     * @param string $kind KIND_DATABASE or KIND_FILES
     * @return list<string>
     */
    public function backupPaths(?string $directory = null, string $kind = self::KIND_DATABASE): array
    {
        return array_column($this->listBackups($directory ?? $this->directory(), $kind), 'path');
    }

    /**
     * Whether mysqldump can be started with the configured path.
     */
    public function dumpToolAvailable(): bool
    {
        return $this->toolAvailable((string) $this->config->get('backup.mysqldump', 'mysqldump'));
    }

    /**
     * Whether the mysql client can be started with the configured path.
     */
    public function clientToolAvailable(): bool
    {
        return $this->toolAvailable((string) $this->config->get('backup.mysql', 'mysql'));
    }

    /**
     * Configured backup directory.
     */
    public function directory(): string
    {
        return (string) $this->config->get('backup.directory');
    }

    /**
     * Manifest path belonging to a backup file.
     */
    public static function manifestPath(string $backupFile): string
    {
        return (string) preg_replace('/\.(?:sql|tar)\.gz\.enc$/', '', $backupFile) . '.manifest.json';
    }

    // ------------------------------------------------------------------ backup internals

    /**
     * Stream mysqldump output through gzip and chunked encryption into $partial, counting
     * rows per table from the INSERT statements as they pass.
     *
     * @param resource $stdout
     * @return array{
     *     sql_sha256: string, sql_bytes: int, chunks: int, header_ok: bool, footer_ok: bool,
     *     tables: array<string, array{rows: int, sample_keys: list<string>}>, triggers: int
     * }
     */
    private function writeEncrypted($stdout, string $partial): array
    {
        $out = fopen($partial, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Could not create the backup file.');
        }
        @chmod($partial, 0600);
        $scan = ['buffer' => '', 'first' => null, 'last' => '', 'tables' => [], 'triggers' => 0, 'insert' => null];
        try {
            $stream = $this->openStream($out, self::FORMAT);
            while (!feof($stdout)) {
                $data = fread($stdout, self::READ_BYTES);
                if ($data === false || $data === '') {
                    continue;
                }
                $this->scan($scan, $data);
                $this->streamWrite($stream, $data);
            }
            $this->scan($scan, "\n");
            $written = $this->streamClose($stream);
        } finally {
            fclose($out);
        }

        return [
            'sql_sha256' => $written['sha256'],
            'sql_bytes' => $written['bytes'],
            'chunks' => $written['chunks'],
            'header_ok' => self::isDumpHeader((string) $scan['first']),
            'footer_ok' => str_starts_with($scan['last'], '-- Dump completed'),
            'tables' => $scan['tables'],
            'triggers' => $scan['triggers'],
        ];
    }

    /**
     * Start a gzip + chunked-encryption stream into an open file, writing the format line.
     *
     * @param resource $out
     * @return array{out: resource, deflate: \DeflateContext, hash: \HashContext, pending: string, index: int, bytes: int}
     */
    private function openStream($out, string $format): array
    {
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($deflate === false) {
            throw new \RuntimeException('Could not start gzip compression.');
        }
        if (fwrite($out, $format . "\n") === false) {
            throw new \RuntimeException('Could not write to the backup file (disk full?).');
        }

        return ['out' => $out, 'deflate' => $deflate, 'hash' => hash_init('sha256'), 'pending' => '', 'index' => 0, 'bytes' => 0];
    }

    /**
     * Add plaintext to the stream: hashed, compressed and written as full chunks.
     *
     * @param array{out: resource, deflate: \DeflateContext, hash: \HashContext, pending: string, index: int, bytes: int} $stream
     */
    private function streamWrite(array &$stream, string $data): void
    {
        $stream['bytes'] += strlen($data);
        hash_update($stream['hash'], $data);
        $stream['pending'] .= (string) deflate_add($stream['deflate'], $data, ZLIB_NO_FLUSH);
        while (strlen($stream['pending']) >= self::CHUNK_BYTES) {
            $this->writeChunk($stream['out'], $stream['index']++, substr($stream['pending'], 0, self::CHUNK_BYTES), false);
            $stream['pending'] = substr($stream['pending'], self::CHUNK_BYTES);
        }
    }

    /**
     * Finish the gzip stream and write the remaining chunks, the last one flagged as last.
     *
     * @param array{out: resource, deflate: \DeflateContext, hash: \HashContext, pending: string, index: int, bytes: int} $stream
     * @return array{sha256: string, bytes: int, chunks: int}
     */
    private function streamClose(array &$stream): array
    {
        $stream['pending'] .= (string) deflate_add($stream['deflate'], '', ZLIB_FINISH);
        while (strlen($stream['pending']) > self::CHUNK_BYTES) {
            $this->writeChunk($stream['out'], $stream['index']++, substr($stream['pending'], 0, self::CHUNK_BYTES), false);
            $stream['pending'] = substr($stream['pending'], self::CHUNK_BYTES);
        }
        $this->writeChunk($stream['out'], $stream['index']++, $stream['pending'], true);
        $stream['pending'] = '';

        return ['sha256' => hash_final($stream['hash']), 'bytes' => $stream['bytes'], 'chunks' => $stream['index']];
    }

    /**
     * @param resource $out
     */
    private function writeChunk($out, int $index, string $data, bool $last): void
    {
        if (fwrite($out, $this->crypto->encrypt(pack('NC', $index, $last ? 1 : 0) . $data) . "\n") === false) {
            throw new \RuntimeException('Could not write to the backup file (disk full?).');
        }
    }

    /**
     * Line-oriented scan of the dump: tables (from CREATE TABLE), row counts and sample keys
     * (from INSERT statements), trigger count, first and last lines. An extended INSERT is either
     * one line (`INSERT INTO `t` VALUES (…),(…);`, MariaDB 10.4 / MySQL) or a header line followed by
     * one tuple per line up to the `;` (newer mariadb-dump); 'insert' holds the table while inside one.
     *
     * @param array{
     *     buffer: string, first: string|null, last: string,
     *     tables: array<string, array{rows: int, sample_keys: list<string>}>, triggers: int, insert: string|null
     * } $scan
     */
    private function scan(array &$scan, string $data): void
    {
        $lines = explode("\n", $scan['buffer'] . $data);
        $scan['buffer'] = (string) array_pop($lines);
        foreach ($lines as $line) {
            $line = rtrim($line, "\r");
            if (rtrim($line) !== self::SANDBOX_LINE) {
                $scan['first'] ??= $line;
            }
            if ($line !== '') {
                $scan['last'] = $line;
            }
            if ($scan['insert'] !== null) {
                self::addTuples($scan, $scan['insert'], $line);
                if (str_ends_with(rtrim($line), ';')) {
                    $scan['insert'] = null;
                }
                continue;
            }
            if (str_starts_with($line, 'CREATE TABLE `') && preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) {
                $scan['tables'][$m[1]] ??= ['rows' => 0, 'sample_keys' => []];
            } elseif (str_starts_with($line, 'INSERT INTO `') && preg_match('/^INSERT INTO `([^`]+)` (?:\([^)]*\) )?VALUES(?: |$)/', $line, $m)) {
                $values = substr($line, strlen($m[0]));
                self::addTuples($scan, $m[1], $values);
                if (!str_ends_with(rtrim($values), ';')) {
                    $scan['insert'] = $m[1];
                }
            } elseif (str_contains($line, 'TRIGGER') && preg_match('/\bCREATE\b.*\bTRIGGER\b/', $line)) {
                $scan['triggers']++;
            }
        }
    }

    /**
     * Add the tuples on one line of an extended INSERT to the table's row count and sample keys.
     *
     * @param array{tables: array<string, array{rows: int, sample_keys: list<string>}>} $scan
     */
    private static function addTuples(array &$scan, string $tableName, string $values): void
    {
        $table = &$scan['tables'][$tableName];
        $table ??= ['rows' => 0, 'sample_keys' => []];
        $first = null;
        $last = null;
        $table['rows'] += self::countTuples($values, $first, $last);
        // Spot-check keys: the first row of the table's first INSERT and the last row seen so far.
        $firstKey = $table['sample_keys'][0] ?? self::sampleKey($first);
        $lastKey = self::sampleKey($last);
        $table['sample_keys'] = array_values(array_unique(array_filter([$firstKey, $lastKey], static fn (?string $k): bool => $k !== null)));
        unset($table);
    }

    /**
     * Count the tuples in the VALUES list of an extended INSERT, honouring quoted strings,
     * and capture the raw first value of the first and last tuple (the primary key).
     */
    private static function countTuples(string $values, ?string &$firstKey, ?string &$lastKey): int
    {
        $count = 0;
        $depth = 0;
        $length = strlen($values);
        $i = 0;
        $tupleStart = 0;
        $firstValueEnd = null;
        while ($i < $length) {
            $i += strcspn($values, "'(),", $i);
            if ($i >= $length) {
                break;
            }
            $char = $values[$i];
            if ($char === "'") {
                $i++;
                while ($i < $length) {
                    $i += strcspn($values, "\\'", $i);
                    if ($i >= $length) {
                        break;
                    }
                    if ($values[$i] === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($i + 1 < $length && $values[$i + 1] === "'") {
                        $i += 2;
                        continue;
                    }
                    break;
                }
            } elseif ($char === '(') {
                $depth++;
                if ($depth === 1) {
                    $count++;
                    $tupleStart = $i + 1;
                    $firstValueEnd = null;
                }
            } elseif ($char === ',' && $depth === 1 && $firstValueEnd === null) {
                $firstValueEnd = $i;
            } elseif ($char === ')') {
                if ($depth === 1) {
                    $key = substr($values, $tupleStart, ($firstValueEnd ?? $i) - $tupleStart);
                    if ($count === 1) {
                        $firstKey = $key;
                    }
                    $lastKey = $key;
                }
                $depth = max(0, $depth - 1);
            }
            $i++;
        }

        return $count;
    }

    /**
     * A usable spot-check key: a short quoted string or integer (never NULL or hex blobs).
     */
    private static function sampleKey(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $raw = trim($raw);
        if (preg_match('/^-?\d+$/', $raw)) {
            return $raw;
        }
        if (strlen($raw) >= 2 && $raw[0] === "'" && str_ends_with($raw, "'")) {
            $value = substr($raw, 1, -1);
            if ($value !== '' && strlen($value) <= self::MAX_SAMPLE_KEY_LENGTH && !str_contains($value, '\\') && !str_contains($value, "'")) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Whether a dump starts with the mysqldump / mariadb-dump header. MariaDB clients since
     * 10.5.25, 10.6.18 and 10.11.8 open the dump with a sandbox-mode directive line first.
     */
    public static function isDumpHeader(string $start): bool
    {
        if (str_starts_with($start, self::SANDBOX_LINE)) {
            $start = ltrim(substr($start, strlen(self::SANDBOX_LINE)), " \t\r\n");
        }

        return str_starts_with($start, '-- MariaDB dump') || str_starts_with($start, '-- MySQL dump');
    }

    // ------------------------------------------------------------------ restore internals

    /**
     * Decrypt and decompress a backup (SQL dump or tar archive), passing the plaintext to $sink
     * piece by piece.
     *
     * @param callable(string): void $sink
     * @param string $format FORMAT or FILES_FORMAT (the expected first line)
     * @return array{sha256: string, bytes: int, chunks: int}
     */
    private function decryptStream(string $file, callable $sink, string $format = self::FORMAT): array
    {
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new \RuntimeException('Could not open the backup file.');
        }
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            throw new \RuntimeException('Could not start gzip decompression.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $expected = 0;
        $finished = false;
        try {
            if (rtrim((string) fgets($in), "\r\n") !== $format) {
                throw new \RuntimeException('Not a POTVMS backup file (expected format "' . $format . '").');
            }
            while (($line = fgets($in)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                if ($finished) {
                    throw new \RuntimeException('Backup file has data after its last chunk (tampered).');
                }
                try {
                    $plain = $this->crypto->decrypt($line);
                } catch (\RuntimeException) {
                    throw new \RuntimeException('Backup chunk ' . $expected . ' failed authentication (wrong APP_KEY, corrupt or tampered).');
                }
                $header = strlen($plain) >= 5 ? unpack('Nindex/Clast', substr($plain, 0, 5)) : false;
                if ($header === false || $header['index'] !== $expected) {
                    throw new \RuntimeException('Backup chunks are out of sequence (tampered or damaged).');
                }
                $data = @inflate_add($inflate, substr($plain, 5), ZLIB_SYNC_FLUSH);
                if ($data === false) {
                    throw new \RuntimeException('Backup chunk ' . $expected . ' could not be decompressed.');
                }
                if ($data !== '') {
                    hash_update($hash, $data);
                    $bytes += strlen($data);
                    $sink($data);
                }
                $finished = $header['last'] === 1;
                $expected++;
            }
        } finally {
            fclose($in);
        }
        if (!$finished) {
            throw new \RuntimeException('Backup file is truncated (last chunk missing).');
        }

        return ['sha256' => hash_final($hash), 'bytes' => $bytes, 'chunks' => $expected];
    }

    /**
     * Pipe the decrypted SQL into the mysql client connected to the target database.
     *
     * @param array{host: string, port: int, name: string, user: string, password: string} $target
     */
    private function runMysql(string $file, array $target, string $expectedSqlSha256): void
    {
        $optionFile = $this->optionFile($target);
        $errorFile = $this->tempFile('pvre');
        $outputFile = $this->tempFile('pvro');
        try {
            $process = proc_open(
                [
                    (string) $this->config->get('backup.mysql', 'mysql'),
                    '--defaults-extra-file=' . $optionFile,
                    '--default-character-set=utf8mb4',
                    '--database=' . $target['name'],
                ],
                [0 => ['pipe', 'r'], 1 => ['file', $outputFile, 'w'], 2 => ['file', $errorFile, 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Could not start the mysql client; check backup.mysql (MYSQL_PATH).');
            }
            $stdin = $pipes[0];
            $streamError = null;
            try {
                $result = $this->decryptStream($file, static function (string $sql) use ($stdin): void {
                    $offset = 0;
                    $length = strlen($sql);
                    while ($offset < $length) {
                        $written = @fwrite($stdin, substr($sql, $offset, self::READ_BYTES));
                        if ($written === false || $written === 0) {
                            throw new \RuntimeException('The mysql client stopped reading (see its error output).');
                        }
                        $offset += $written;
                    }
                });
                if (!hash_equals($expectedSqlSha256, $result['sha256'])) {
                    $streamError = new \RuntimeException('Decrypted SQL does not match the manifest checksum.');
                }
            } catch (\RuntimeException $e) {
                $streamError = $e;
            } finally {
                @fclose($stdin);
                $exitCode = proc_close($process);
            }
            if ($exitCode !== 0) {
                throw new \RuntimeException('mysql client failed (exit ' . $exitCode . '): ' . $this->firstLine($errorFile), 0, $streamError);
            }
            if ($streamError !== null) {
                throw $streamError;
            }
        } finally {
            @unlink($optionFile);
            @unlink($errorFile);
            @unlink($outputFile);
        }
    }

    /**
     * Compare the restored database with the manifest: row counts, sample keys, triggers.
     *
     * @param array<string, mixed> $manifest
     * @return array{
     *     ok: bool, tables: list<array{table: string, expected: int, actual: int|null, samples: bool, ok: bool}>,
     *     extra_tables: list<string>, missing_triggers: list<string>, restored_rows: int
     * }
     */
    private function verifyRestore(ReportRepository $target, array $manifest): array
    {
        $present = $target->tableNames();
        $tables = [];
        $restoredRows = 0;
        $ok = true;
        /** @var array<string, array{rows: int, sample_keys: list<string>}> $expectedTables */
        $expectedTables = (array) $manifest['tables'];
        foreach ($expectedTables as $table => $expected) {
            $table = (string) $table;
            $actual = in_array($table, $present, true) ? $target->rowCount($table) : null;
            $samples = true;
            $keys = array_map('strval', (array) ($expected['sample_keys'] ?? []));
            if ($actual !== null && $keys !== []) {
                $column = $target->firstColumn($table);
                $samples = $column !== null && $target->countKeys($table, $column, $keys) === count(array_unique($keys));
            }
            $tableOk = $actual === (int) $expected['rows'] && $samples;
            $ok = $ok && $tableOk;
            $restoredRows += (int) $actual;
            $tables[] = ['table' => $table, 'expected' => (int) $expected['rows'], 'actual' => $actual, 'samples' => $samples, 'ok' => $tableOk];
        }
        $missingTriggers = [];
        if ((int) ($manifest['triggers'] ?? 0) > count($target->triggerNames())) {
            $missingTriggers[] = 'expected ' . (int) $manifest['triggers'] . ', found ' . count($target->triggerNames());
            $ok = false;
        }

        return [
            'ok' => $ok,
            'tables' => $tables,
            'extra_tables' => array_values(array_diff($present, array_map('strval', array_keys($expectedTables)))),
            'missing_triggers' => $missingTriggers,
            'restored_rows' => $restoredRows,
        ];
    }

    /**
     * Record a restore in the configured database's audit log (best effort: the live
     * database may be the one being rebuilt).
     *
     * @param array<string, scalar|null> $context PII-free summary (file name, target, counts)
     */
    private function auditRestore(string $action, string $subjectId, bool $ok, array $context): void
    {
        try {
            $this->db->transaction(fn () => $this->audit->record(
                $action,
                'job',
                $subjectId,
                $ok ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_FAILED,
                context: $context,
            ));
        } catch (\Throwable) {
            // The restore itself succeeded or failed on its own terms; the CLI reports both.
        }
    }

    /**
     * @param string $format FORMAT (database dump) or FILES_FORMAT (file archive)
     * @return array<string, mixed>
     */
    private function readManifest(string $file, string $format = self::FORMAT): array
    {
        $path = self::manifestPath($file);
        if (!is_file($path)) {
            throw new \RuntimeException('Manifest not found next to the backup (' . basename($path) . '); restore verification needs it.');
        }
        $manifest = json_decode((string) file_get_contents($path), true);
        if (
            !is_array($manifest)
            || ($manifest['format'] ?? null) !== $format
            || !isset($manifest['sha256'])
            || ($format === self::FILES_FORMAT
                ? !isset($manifest['files'], $manifest['tar_sha256']) || !is_array($manifest['files'])
                : !isset($manifest['tables'], $manifest['sql_sha256']))
        ) {
            throw new \RuntimeException('The manifest is not a valid POTVMS backup manifest.');
        }

        return $manifest;
    }

    // ------------------------------------------------------------------ file backup internals

    /**
     * Stream the files as a POSIX ustar archive through gzip and chunked encryption into
     * $partial, hashing each file as it is read. No plaintext archive is written anywhere.
     *
     * @param array<string, string> $files archive path => absolute path
     * @return array{tar_sha256: string, tar_bytes: int, chunks: int, files: array<string, array{bytes: int, sha256: string}>}
     */
    private function writeArchive(array $files, string $partial): array
    {
        $out = fopen($partial, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Could not create the file backup.');
        }
        @chmod($partial, 0600);
        $entries = [];
        try {
            $stream = $this->openStream($out, self::FILES_FORMAT);
            foreach ($files as $name => $path) {
                $entries[$name] = $this->archiveFile($stream, $name, $path);
            }
            $this->streamWrite($stream, str_repeat("\0", 2 * self::TAR_BLOCK)); // end-of-archive marker
            $written = $this->streamClose($stream);
        } finally {
            fclose($out);
        }

        return ['tar_sha256' => $written['sha256'], 'tar_bytes' => $written['bytes'], 'chunks' => $written['chunks'], 'files' => $entries];
    }

    /**
     * Append one file (header block, content, padding to a whole block) to the archive stream.
     *
     * @param array{out: resource, deflate: \DeflateContext, hash: \HashContext, pending: string, index: int, bytes: int} $stream
     * @return array{bytes: int, sha256: string}
     */
    private function archiveFile(array &$stream, string $name, string $path): array
    {
        self::assertArchivePath($name);
        clearstatcache(true, $path);
        $size = @filesize($path);
        $in = $size === false ? false : @fopen($path, 'rb');
        if ($size === false || $in === false) {
            throw new \RuntimeException('Could not read ' . $name . ' for the file backup.');
        }
        $hash = hash_init('sha256');
        try {
            $this->streamWrite($stream, self::tarHeader($name, $size, (int) filemtime($path)));
            $remaining = $size;
            while ($remaining > 0) {
                $data = fread($in, min(self::READ_BYTES, $remaining));
                if ($data === false || $data === '') {
                    throw new \RuntimeException($name . ' changed while it was being backed up; run the backup again.');
                }
                hash_update($hash, $data);
                $this->streamWrite($stream, $data);
                $remaining -= strlen($data);
            }
        } finally {
            fclose($in);
        }
        $padding = (self::TAR_BLOCK - $size % self::TAR_BLOCK) % self::TAR_BLOCK;
        if ($padding > 0) {
            $this->streamWrite($stream, str_repeat("\0", $padding));
        }

        return ['bytes' => $size, 'sha256' => hash_final($hash)];
    }

    /**
     * A ustar header block for a regular file; paths longer than 100 bytes use the prefix field.
     */
    private static function tarHeader(string $name, int $size, int $mtime): string
    {
        $prefix = '';
        if (strlen($name) > 100) {
            $split = strrpos(substr($name, 0, 156), '/');
            if ($split === false || strlen($name) - $split - 1 > 100) {
                throw new \RuntimeException('Path too long for the file backup: ' . $name);
            }
            $prefix = substr($name, 0, $split);
            $name = substr($name, $split + 1);
        }
        if ($size >= 8 ** 11) {
            throw new \RuntimeException('File too large for the file backup: ' . $name);
        }
        $header = pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $name,
            sprintf('%07o', 0640),
            sprintf('%07o', 0),
            sprintf('%07o', 0),
            sprintf('%011o', $size),
            sprintf('%011o', max(0, $mtime)),
            str_repeat(' ', 8),
            '0',
            '',
            'ustar',
            '00',
            '',
            '',
            '',
            '',
            $prefix,
            '',
        );

        return substr_replace($header, sprintf('%06o', array_sum((array) unpack('C*', $header))) . "\0 ", 148, 8);
    }

    /**
     * Decrypt, decompress and unpack a file backup. Without $target nothing is written; with
     * it, each file goes to <target>/<path>.part and is moved into place only when its size and
     * SHA-256 equal the entry in $expected (the manifest).
     *
     * @param array<string, array{bytes: int, sha256: string}>|null $expected
     * @return array{
     *     tar_sha256: string, tar_bytes: int, chunks: int,
     *     files: array<string, array{bytes: int, sha256: string}>, written: list<string>
     * }
     */
    private function readArchive(string $file, ?string $target = null, ?array $expected = null): array
    {
        $tar = [
            'buffer' => '', 'entry' => null, 'skip' => 0, 'ended' => false,
            'files' => [], 'written' => [], 'target' => $target, 'expected' => $expected ?? [],
        ];
        try {
            $result = $this->decryptStream($file, function (string $data) use (&$tar): void {
                $this->untar($tar, $data);
            }, self::FILES_FORMAT);
        } finally {
            if (is_resource($tar['entry']['handle'] ?? null)) {
                fclose($tar['entry']['handle']);
                @unlink($tar['entry']['part']);
            }
        }
        if (!$tar['ended'] || $tar['entry'] !== null || $tar['buffer'] !== '') {
            throw new \RuntimeException('The file backup archive is incomplete (no end-of-archive marker).');
        }
        ksort($tar['files'], SORT_STRING);

        return [
            'tar_sha256' => $result['sha256'],
            'tar_bytes' => $result['bytes'],
            'chunks' => $result['chunks'],
            'files' => $tar['files'],
            'written' => $tar['written'],
        ];
    }

    /**
     * Feed decompressed tar bytes to the unpacker state of readArchive().
     *
     * @param array<string, mixed> $tar
     */
    private function untar(array &$tar, string $data): void
    {
        $buffer = $tar['buffer'] . $data;
        $length = strlen($buffer);
        $pos = 0;
        while ($pos < $length) {
            if ($tar['ended']) {
                if (strspn($buffer, "\0", $pos) !== $length - $pos) {
                    throw new \RuntimeException('The file backup has data after its end-of-archive marker (tampered).');
                }
                $pos = $length;
            } elseif ($tar['skip'] > 0) {
                $step = min($tar['skip'], $length - $pos);
                $tar['skip'] -= $step;
                $pos += $step;
            } elseif ($tar['entry'] !== null) {
                $piece = substr($buffer, $pos, min($tar['entry']['remaining'], $length - $pos));
                $pos += strlen($piece);
                hash_update($tar['entry']['hash'], $piece);
                if ($tar['entry']['handle'] !== null && fwrite($tar['entry']['handle'], $piece) === false) {
                    throw new \RuntimeException('Could not write ' . $tar['entry']['name'] . ' (disk full?).');
                }
                $tar['entry']['remaining'] -= strlen($piece);
                if ($tar['entry']['remaining'] === 0) {
                    $this->finishEntry($tar);
                }
            } elseif ($length - $pos < self::TAR_BLOCK) {
                break;
            } else {
                $block = substr($buffer, $pos, self::TAR_BLOCK);
                $pos += self::TAR_BLOCK;
                if (strspn($block, "\0") === self::TAR_BLOCK) {
                    $tar['ended'] = true;
                } else {
                    $this->startEntry($tar, $block);
                }
            }
        }
        $tar['buffer'] = substr($buffer, $pos);
    }

    /**
     * Parse and check a header block and open the entry (writing to a .part file with a target).
     *
     * @param array<string, mixed> $tar
     */
    private function startEntry(array &$tar, string $block): void
    {
        $header = (array) unpack(
            'Z100name/a8mode/a8uid/a8gid/Z12size/a12mtime/Z8checksum/a1type/a100link/Z6magic/a2version/a64owner/a16device/Z155prefix',
            $block,
        );
        $checksum = array_sum((array) unpack('C*', substr_replace($block, str_repeat(' ', 8), 148, 8)));
        $size = trim((string) $header['size']);
        if (
            !str_starts_with((string) $header['magic'], 'ustar')
            || !preg_match('/^[0-7]+$/', trim((string) $header['checksum'])) || octdec(trim((string) $header['checksum'])) !== $checksum
            || !preg_match('/^[0-7]{1,11}$/', $size)
        ) {
            throw new \RuntimeException('The file backup archive has a damaged header.');
        }
        if (!in_array($header['type'], ['0', "\0"], true)) {
            throw new \RuntimeException('The file backup archive contains an entry that is not a regular file.');
        }
        $name = ($header['prefix'] !== '' ? $header['prefix'] . '/' : '') . $header['name'];
        self::assertArchivePath($name);
        if (isset($tar['files'][$name])) {
            throw new \RuntimeException('The file backup archive contains ' . $name . ' twice.');
        }
        $bytes = (int) octdec($size);
        $entry = ['name' => $name, 'bytes' => $bytes, 'remaining' => $bytes, 'hash' => hash_init('sha256'), 'handle' => null, 'part' => null];
        if ($tar['target'] !== null && isset($tar['expected'][$name])) {
            $path = $tar['target'] . '/' . $name;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0750, true) && !is_dir(dirname($path))) {
                throw new \RuntimeException('Could not create the directory for ' . $name . '.');
            }
            $entry['part'] = $path . '.part';
            $entry['handle'] = @fopen($entry['part'], 'wb');
            if ($entry['handle'] === false) {
                throw new \RuntimeException('Could not write ' . $name . '.');
            }
        }
        $tar['entry'] = $entry;
        if ($bytes === 0) {
            $this->finishEntry($tar);
        }
    }

    /**
     * Close the current entry: record its size and SHA-256, and with a target move the .part
     * file into place only if it matches the manifest (otherwise delete it).
     *
     * @param array<string, mixed> $tar
     */
    private function finishEntry(array &$tar): void
    {
        $entry = $tar['entry'];
        $tar['entry'] = null;
        $tar['skip'] = (self::TAR_BLOCK - $entry['bytes'] % self::TAR_BLOCK) % self::TAR_BLOCK;
        $sha256 = hash_final($entry['hash']);
        $tar['files'][$entry['name']] = ['bytes' => $entry['bytes'], 'sha256' => $sha256];
        if ($entry['handle'] === null) {
            return;
        }
        fclose($entry['handle']);
        $expected = $tar['expected'][$entry['name']];
        $final = substr($entry['part'], 0, -strlen('.part'));
        if ($expected['bytes'] === $entry['bytes'] && hash_equals($expected['sha256'], $sha256) && rename($entry['part'], $final)) {
            $tar['written'][] = $entry['name'];
        } else {
            @unlink($entry['part']);
        }
    }

    /**
     * The manifest's file list, normalised (archive path => bytes, sha256) and sorted. Every
     * path must pass assertArchivePath(), like the archive's own entries.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, array{bytes: int, sha256: string}>
     */
    private static function manifestFiles(array $manifest): array
    {
        $files = [];
        foreach ((array) $manifest['files'] as $name => $entry) {
            self::assertArchivePath((string) $name);
            $files[(string) $name] = ['bytes' => (int) ($entry['bytes'] ?? -1), 'sha256' => (string) ($entry['sha256'] ?? '')];
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Regular files under <root>/documents and <root>/certificates (symbolic links are not
     * followed), as archive path => absolute path, sorted.
     *
     * @return array<string, string>
     */
    private function filesUnder(string $root): array
    {
        $files = [];
        foreach (self::FILE_SOURCES as $source) {
            $directory = rtrim(str_replace('\\', '/', $root), '/') . '/' . $source;
            if (!is_dir($directory)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                /** @var \SplFileInfo $item */
                if ($item->isLink() || !$item->isFile() || str_ends_with($item->getFilename(), '.part')) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($directory) + 1));
                $files[$source . '/' . $relative] = $item->getPathname();
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * The live storage root (the parent of storage/documents).
     */
    private function storageRoot(): string
    {
        return dirname($this->storage->path(self::FILE_SOURCES[0]));
    }

    /**
     * An archive path must be a relative path inside one of FILE_SOURCES: no "..", ".", empty
     * segments, backslashes, drive letters or control characters (restores never escape the target).
     */
    private static function assertArchivePath(string $name): void
    {
        $segments = explode('/', $name);
        if (
            count($segments) < 2
            || !in_array($segments[0], self::FILE_SOURCES, true)
            || array_intersect($segments, ['', '.', '..']) !== []
            || preg_match('/[\x00-\x1F\x7F\\\\:]/', $name)
        ) {
            throw new \RuntimeException('Unsafe or unsupported path in the file backup: ' . $name);
        }
    }

    /**
     * Whether two paths name the same existing directory (case-insensitive on Windows).
     */
    private static function samePath(string $a, string $b): bool
    {
        $a = realpath($a);
        $b = realpath($b);
        if ($a === false || $b === false) {
            return false;
        }
        $a = rtrim(str_replace('\\', '/', $a), '/');
        $b = rtrim(str_replace('\\', '/', $b), '/');

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Temporary MySQL option file holding the credentials (0600, deleted by the caller).
     *
     * @param array{host: string, port: int, name: string, user: string, password: string} $database
     */
    private function optionFile(array $database): string
    {
        $path = $this->tempFile('pvdb');
        $lines = [
            '[client]',
            'host=' . self::optionValue((string) $database['host']),
            'port=' . (int) $database['port'],
            'user=' . self::optionValue((string) $database['user']),
            'password=' . self::optionValue((string) $database['password']),
        ];
        if (file_put_contents($path, implode("\n", $lines) . "\n") === false) {
            @unlink($path);
            throw new \RuntimeException('Could not write the temporary credentials file.');
        }

        return $path;
    }

    /**
     * Quote a value for a MySQL option file (backslash escapes inside double quotes).
     */
    private static function optionValue(string $value): string
    {
        if (preg_match('/[\r\n]/', $value)) {
            throw new \RuntimeException('Database credentials must not contain line breaks.');
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    private function tempFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file.');
        }
        @chmod($path, 0600);

        return $path;
    }

    private function firstLine(string $file): string
    {
        $text = is_file($file) ? trim((string) file_get_contents($file, false, null, 0, 2000)) : '';
        $lines = preg_split('/\R/', $text) ?: [];
        foreach ($lines as $line) {
            if (trim($line) !== '' && !str_contains(strtolower($line), 'warning')) {
                return trim($line);
            }
        }

        return $text === '' ? 'no error output' : trim((string) ($lines[0] ?? ''));
    }

    /**
     * @return array{host: string, port: int, name: string, user: string, password: string, time_zone?: string}
     */
    private function databaseConfig(): array
    {
        /** @var array{host: string, port: int, name: string, user: string, password: string, time_zone?: string} $database */
        $database = $this->config->require('database');

        return $database;
    }

    /**
     * Fingerprint of a config key value ("base64:..."): one-way and truncated, so a manifest
     * can name the key a backup needs. Unchanged since the first backups, so old manifests
     * keep matching.
     */
    public static function keyFingerprint(string $configKey): string
    {
        return substr(hash('sha256', 'potvms-backup-key-id|' . $configKey), 0, 16);
    }

    /**
     * Whether a manifest's key_id names a key in the installed keyring: APP_KEY, or a retired
     * key kept in APP_PREVIOUS_KEYS by bin/rotate-keys.php (a backup taken before a key
     * rotation stays verifiable and restorable after it).
     */
    public function keyInstalled(?string $keyId): bool
    {
        if ($keyId === null || $keyId === '') {
            return false;
        }
        $keys = [(string) $this->config->get('app.key', ''), ...(array) $this->config->get('app.previous_keys', [])];
        foreach ($keys as $configKey) {
            if (is_string($configKey) && $configKey !== '' && hash_equals(self::keyFingerprint($configKey), $keyId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fingerprint of APP_KEY, the key new backups are encrypted with.
     */
    private function keyId(): string
    {
        return self::keyFingerprint((string) $this->config->get('app.key', ''));
    }

    /**
     * Refuse a restore when the manifest names a key that is not installed.
     *
     * @param array<string, mixed> $manifest
     */
    private function assertKeyInstalled(array $manifest): void
    {
        $keyId = isset($manifest['key_id']) && is_string($manifest['key_id']) ? $manifest['key_id'] : null;
        if (!$this->keyInstalled($keyId)) {
            throw new \RuntimeException('This backup was encrypted with a different APP_KEY (key id ' . ($keyId ?? '?')
                . ') that is in neither APP_KEY nor APP_PREVIOUS_KEYS. Install the matching key from the key backup first.');
        }
    }

    private function ensureDirectory(string $directory): string
    {
        $directory = rtrim(str_replace('\\', '/', $directory), '/');
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the backup directory.');
        }

        return $directory;
    }

    private function freeFileName(string $directory, string $kind): string
    {
        [$prefix, $suffix] = self::NAMES[$kind];
        $base = $directory . '/' . $prefix . date('Ymd-His');
        $file = $base . $suffix;
        for ($n = 2; is_file($file) || is_file($file . '.part'); $n++) {
            $file = $base . '-' . $n . $suffix;
        }

        return $file;
    }

    private function writeFile(string $path, string $contents): void
    {
        if (file_put_contents($path . '.tmp', $contents, LOCK_EX) === false || !rename($path . '.tmp', $path)) {
            throw new \RuntimeException('Could not write ' . basename($path) . '.');
        }
    }

    /**
     * Backups of one kind in a directory, oldest first.
     *
     * @return list<array{path: string, created_at: \DateTimeImmutable}>
     */
    private function listBackups(string $directory, string $kind): array
    {
        [$prefix, $suffix, $pattern] = self::NAMES[$kind] ?? throw new \InvalidArgumentException('Unknown backup kind.');
        $backups = [];
        foreach (glob(rtrim($directory, '/\\') . '/' . $prefix . '*' . $suffix) ?: [] as $path) {
            if (preg_match($pattern, basename($path), $m)) {
                $created = \DateTimeImmutable::createFromFormat('Ymd-His', $m[1]);
                if ($created !== false) {
                    $backups[] = ['path' => $path, 'created_at' => $created];
                }
            }
        }
        usort($backups, static fn (array $a, array $b): int => [$a['created_at'], $a['path']] <=> [$b['created_at'], $b['path']]);

        return $backups;
    }

    private function toolAvailable(string $binary): bool
    {
        $process = @proc_open([$binary, '--version'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }
}
