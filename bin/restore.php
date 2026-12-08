<?php

declare(strict_types=1);

/*
 * Restore an encrypted POTVMS backup and verify it (FR12, POTVMS.md §5.15, TC10, TC17).
 *
 *   php bin/restore.php <backup-file> --database=<name> [--force]
 *        decrypt + gunzip + load into <name> with the mysql client, then verify that every
 *        table's row count equals the manifest and the manifest's sample keys exist
 *   php bin/restore.php --files <archive> --target=<dir> [--force]
 *        decrypt + unpack a file backup (uploaded documents, certificate PDFs) into <dir>/documents
 *        and <dir>/certificates, then verify every file's size and SHA-256 against the manifest
 *   php bin/restore.php --verify <backup-file | archive>
 *        integrity check only (checksum, GCM authentication, chunk order, dump header/footer;
 *        for a file archive the tar structure and every file against the manifest)
 *   php bin/restore.php --list
 *        database and file backups in the configured directory, newest last
 *
 * Safety: refuses to restore over the live configured database or storage directory, or into
 * a database that already has tables / a directory that already holds documents or
 * certificates, unless --force is given. Needs the same APP_KEY that encrypted the backup
 * (the manifest's key_id says which one). See docs/backup-restore.md.
 *
 * Exit codes: 0 restore verified / file intact, 1 failure, 2 usage error.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\RequestContext;
use App\Services\BackupService;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$usage = "Usage:\n"
    . "  php bin/restore.php <backup-file> --database=<name> [--force]\n"
    . "  php bin/restore.php --files <archive> --target=<dir> [--force]\n"
    . "  php bin/restore.php --verify <backup-file | archive>\n"
    . "  php bin/restore.php --list\n";

$file = null;
$database = null;
$target = null;
$force = false;
$mode = 'restore';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif ($arg === '--verify') {
        $mode = 'verify';
    } elseif ($arg === '--list') {
        $mode = 'list';
    } elseif ($arg === '--files') {
        $mode = $mode === 'restore' ? 'files' : $mode;
    } elseif (str_starts_with($arg, '--database=')) {
        $database = substr($arg, strlen('--database='));
    } elseif (str_starts_with($arg, '--target=')) {
        $target = substr($arg, strlen('--target='));
    } elseif (!str_starts_with($arg, '--') && $file === null) {
        $file = $arg;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n\n{$usage}");
        exit(2);
    }
}

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
$container->get(RequestContext::class)->setCli('restore');
$backups = $container->get(BackupService::class);

if ($mode === 'list') {
    foreach ([BackupService::KIND_DATABASE => 'Database backups', BackupService::KIND_FILES => 'File backups'] as $kind => $title) {
        echo $title . ":\n";
        foreach ($backups->backupPaths(null, $kind) as $path) {
            printf("  %-44s %10s KB\n", basename($path), number_format((int) filesize($path) / 1024, 1));
        }
        $latest = $backups->latestBackup(null, $kind);
        echo $latest === null ? "  none found in {$backups->directory()}\n" : "  Latest: {$latest['file']} ({$latest['age_hours']} h old)\n";
    }
    exit(0);
}

if (
    $file === null
    || ($mode === 'restore' && ($database === null || $database === '' || $target !== null))
    || ($mode === 'files' && ($target === null || $target === '' || $database !== null))
) {
    fwrite(STDERR, $usage);
    exit(2);
}
$isArchive = str_ends_with($file, '.tar.gz.enc');

try {
    if ($mode === 'verify' && $isArchive) {
        $started = microtime(true);
        $result = $backups->verifyFiles($file);
        printf(
            "INTEGRITY OK: %s — %d chunk(s), %d file(s), %s KB%s (%.2f s)\n",
            basename($file),
            $result['chunks'],
            $result['files'],
            number_format($result['total_bytes'] / 1024, 1),
            $result['manifest_checked'] ? ', every file matches the manifest' : ' (no manifest found: files not checked against it)',
            microtime(true) - $started,
        );
        exit(0);
    }
    if ($mode === 'verify') {
        $started = microtime(true);
        $result = $backups->verify($file);
        printf(
            "INTEGRITY OK: %s — %d chunk(s), %s KB of SQL, sha256 %s (%.2f s)\n",
            basename($file),
            $result['chunks'],
            number_format($result['sql_bytes'] / 1024, 1),
            $result['sql_sha256'],
            microtime(true) - $started,
        );
        exit(0);
    }

    if ($mode === 'files') {
        echo 'Restoring files from ' . basename($file) . " into \"{$target}\"" . ($force ? ' (--force)' : '') . "\n";
        $report = $backups->restoreFiles($file, (string) $target, $force, static function (string $line): void {
            echo '  ' . $line . "\n";
        });
    } else {
        echo 'Restoring ' . basename($file) . " into database \"{$database}\"" . ($force ? ' (--force)' : '') . "\n";
        $report = $backups->restore($file, (string) $database, $force, static function (string $line): void {
            echo '  ' . $line . "\n";
        });
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($mode === 'files') {
    echo "\nRestore verification (size and SHA-256 of every file against the manifest):\n";
    printf("  %-14s %10s %10s  %s\n", 'directory', 'expected', 'restored', 'result');
    foreach ($report['sources'] as $source => $counts) {
        $ok = $counts['expected'] === $counts['restored'];
        printf("  %-14s %10d %10d  %s\n", $source, $counts['expected'], $counts['restored'], $ok ? 'ok' : 'MISMATCH');
    }
    foreach ($report['mismatched'] as $name) {
        echo "  MISMATCH: {$name} (not restored, or differs from the manifest)\n";
    }
    foreach ($report['missing'] as $name) {
        echo "  MISSING: {$name} (in the manifest but not in the archive)\n";
    }
    foreach ($report['unexpected'] as $name) {
        echo "  UNEXPECTED: {$name} (in the archive but not in the manifest; not restored)\n";
    }
    if (!$report['archive_ok']) {
        echo "  The archive's tar checksum differs from the manifest.\n";
    }
    if ($report['extra'] !== []) {
        echo '  note: ' . count($report['extra']) . " file(s) in the target are not in the backup and were left as they are\n";
    }
    printf(
        "\nTimings: checks %.2f s, restore %.2f s, verification %.2f s\n",
        $report['timings']['checks'] ?? 0,
        $report['timings']['restore'] ?? 0,
        $report['timings']['verification'] ?? 0,
    );
    if ($report['ok']) {
        printf(
            "FILES RESTORE VERIFIED: %d file(s), %s KB match the manifest.\n",
            $report['restored'],
            number_format($report['restored_bytes'] / 1024, 1),
        );
        exit(0);
    }
    fwrite(STDERR, "FILES RESTORE FAILED VERIFICATION: the restored files do not match the manifest.\n");
    exit(1);
}

echo "\nRestore verification (row counts and spot-checks against the manifest):\n";
printf("  %-34s %10s %10s %6s  %s\n", 'table', 'expected', 'restored', 'keys', 'result');
foreach ($report['tables'] as $table) {
    printf(
        "  %-34s %10d %10s %6s  %s\n",
        $table['table'],
        $table['expected'],
        $table['actual'] === null ? 'missing' : (string) $table['actual'],
        $table['samples'] ? 'ok' : 'FAIL',
        $table['ok'] ? 'ok' : 'MISMATCH',
    );
}
foreach ($report['extra_tables'] as $extra) {
    echo "  note: table {$extra} exists in the target but not in the backup\n";
}
foreach ($report['missing_triggers'] as $missing) {
    echo "  triggers: {$missing}\n";
}
printf(
    "\nTimings: checks %.2f s, restore %.2f s, verification %.2f s\n",
    $report['timings']['checks'] ?? 0,
    $report['timings']['restore'] ?? 0,
    $report['timings']['verification'] ?? 0,
);

if ($report['ok']) {
    printf(
        "RESTORE VERIFIED: %d tables, %d rows match the manifest.\n",
        count($report['tables']),
        $report['restored_rows'],
    );
    exit(0);
}
fwrite(STDERR, "RESTORE FAILED VERIFICATION: the restored database does not match the manifest.\n");
exit(1);
