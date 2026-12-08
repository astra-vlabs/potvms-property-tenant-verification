<?php

declare(strict_types=1);

/*
 * Rotate the encryption key (APP_KEY) and/or the lookup-hash pepper (HASH_PEPPER): FR12,
 * POTVMS.md §5.15 "Encryption key backup and rotation procedure". Runbook and consequences:
 * docs/backup-restore.md §4.1. Stop the web server and cron first.
 *
 *   php bin/rotate-keys.php --key --pepper --dry-run    what would change (writes nothing)
 *   php bin/rotate-keys.php --key --pepper --confirm    rotate both
 *   php bin/rotate-keys.php --key --confirm             rotate the encryption key only
 *
 *   --key            generate a new APP_KEY and re-encrypt every *_encrypted value with it; the
 *                    old key moves to APP_PREVIOUS_KEYS (older backups stay restorable)
 *   --pepper         generate a new HASH_PEPPER and recompute every lookup hash that has an
 *                    encrypted source; unused reset and email verification links, usable consent
 *                    codes and rate-limit counters are invalidated. The old pepper is discarded.
 *   --dry-run        decrypt and count everything, change nothing (no backup, no env write)
 *   --confirm        required for a real run
 *   --skip-backup    don't take the verified database backup first (not recommended)
 *   --allow-legacy   rotate the pepper although some hashes have no encrypted source; they are
 *                    listed, left unchanged and never match a lookup again
 *   --env-file=PATH  env file holding the installed keys, rewritten on success (default
 *                    config/env.php; required under APP_ENV=testing)
 *   --database=NAME  rotate a copy instead of the configured database, e.g. a restored backup
 *                    for a rehearsal; needs --env-file pointing at a copy of env.php (no
 *                    backup is taken of a copy)
 *
 * Order of a real run: checks → verified backup → re-encrypt / rehash / invalidate + audit
 * (security.key_rotation) in ONE transaction, with the new env file written to a temporary
 * file and checked before the commit → atomic rename over the env file. New secrets are
 * generated here and are never accepted on, or printed to, the command line: only key ids and
 * pepper ids (one-way fingerprints) are printed.
 *
 * Exit codes: 0 done / dry run clean, 1 failed (nothing changed) / dry run found problems,
 * 2 usage error or refused.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\RequestContext;
use App\Repositories\KeyRotationRepository;
use App\Services\BackupService;
use App\Services\EnvFileUpdater;
use App\Services\KeyRotationService;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$usage = "Usage:\n"
    . "  php bin/rotate-keys.php (--key | --pepper | --key --pepper) --dry-run [--env-file=PATH] [--database=NAME]\n"
    . "  php bin/rotate-keys.php (--key | --pepper | --key --pepper) --confirm [--skip-backup] [--allow-legacy]\n"
    . "                          [--env-file=PATH --database=NAME]\n"
    . "See docs/backup-restore.md section 4.1.\n";

$refuse = static function (string $message): never {
    fwrite(STDERR, 'REFUSED: ' . $message . "\n");
    exit(2);
};
$fail = static function (string $message): never {
    fwrite(STDERR, 'FAILED: ' . $message . "\n");
    exit(1);
};

$flags = ['key' => false, 'pepper' => false, 'dry-run' => false, 'confirm' => false, 'skip-backup' => false, 'allow-legacy' => false];
$envFile = null;
$database = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--') && array_key_exists(substr($arg, 2), $flags)) {
        $flags[substr($arg, 2)] = true;
    } elseif (str_starts_with($arg, '--env-file=')) {
        $envFile = substr($arg, strlen('--env-file='));
    } elseif (str_starts_with($arg, '--database=')) {
        $database = substr($arg, strlen('--database='));
    } elseif ($arg === '--help') {
        echo $usage;
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n\n{$usage}");
        exit(2);
    }
}
if (!$flags['key'] && !$flags['pepper']) {
    fwrite(STDERR, "Nothing to rotate: pass --key, --pepper or both.\n\n{$usage}");
    exit(2);
}
$dryRun = $flags['dry-run'];
if (!$dryRun && !$flags['confirm']) {
    $refuse('a real rotation needs --confirm. Run it with --dry-run first to see what would change.');
}

// ── Which env file and which database ────────────────────────────────────────────────
$liveEnvPath = (string) (getenv('POTVMS_ENV_FILE') ?: $basePath . '/config/env.php');
$envPath = $envFile ?? $liveEnvPath;
if ($envPath === '' || !is_file($envPath)) {
    $refuse('env file not found: ' . $envPath);
}
$isLiveEnv = realpath($envPath) === realpath($liveEnvPath);

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
$container->get(RequestContext::class)->setCli('rotate-keys');
$config = $container->get(Config::class);
if ($config->get('app.env') === 'testing' && $isLiveEnv) {
    $refuse('APP_ENV=testing: config/env.php is never used by this command under testing. Pass --env-file=<a copy>.');
}
$configuredDatabase = (string) $config->get('database.name');
$target = $database ?? $configuredDatabase;
if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $target)) {
    $refuse('invalid database name (letters, digits and underscore only).');
}
$isConfiguredDatabase = $target === $configuredDatabase;
if (!$dryRun && $isConfiguredDatabase && !$isLiveEnv) {
    $refuse('rotating the configured database must rewrite config/env.php, or the application would lose its keys. '
        . 'Use --env-file only with --database=<copy> or --dry-run.');
}
if (!$dryRun && !$isConfiguredDatabase && $isLiveEnv) {
    $refuse('--database=<copy> needs --env-file=<copy of env.php>: rotating a copy must not change the live keys.');
}
if (!$isConfiguredDatabase) {
    /** @var array<string, mixed> $items */
    $items = require $basePath . '/config/config.php';
    $items['database']['name'] = $target;
    $config = new Config($items);
    $container->instance(Config::class, $config);
    $container->instance(Database::class, new Database($config->require('database')));
}
$db = $container->get(Database::class);
try {
    $isPotvms = $container->get(KeyRotationRepository::class)->tableExists('migrations');
} catch (\PDOException) {
    $isPotvms = false;
}
if (!$isPotvms) {
    $refuse("database \"{$target}\" does not exist or is not a migrated POTVMS database.");
}

// ── Installed and new keys ───────────────────────────────────────────────────────────
try {
    $env = EnvFileUpdater::read($envPath);
    $oldKey = (string) ($env['APP_KEY'] ?? '');
    $oldPepper = (string) ($env['HASH_PEPPER'] ?? '');
    $oldPrevious = array_values(array_filter((array) ($env['APP_PREVIOUS_KEYS'] ?? []), 'is_string'));
    $oldKeyring = Crypto::fromConfig($oldKey, $oldPrevious);
    $oldHasher = new Hasher($oldPepper);
} catch (\Throwable $e) {
    $refuse('the installed keys in ' . $envPath . ' are unusable: ' . $e->getMessage());
}
if ($oldKey !== (string) $config->get('app.key') || $oldPepper !== (string) $config->get('app.hash_pepper')) {
    $refuse('the env file does not hold the APP_KEY and HASH_PEPPER the application is running with.');
}
if (!$dryRun && (!is_writable($envPath) || !is_writable(dirname($envPath)))) {
    $refuse($envPath . ' or its directory is not writable by this user; the new keys could not be installed.');
}

$newKey = $oldKey;
$newPrevious = $oldPrevious;
if ($flags['key']) {
    do {
        $newKey = Crypto::generateConfigKey();
    } while (in_array(Crypto::keyIdFor(Crypto::decodeConfigKey($newKey)), $oldKeyring->keyIds(), true));
    $newPrevious = array_values(array_unique([...$oldPrevious, $oldKey]));
}
$newPepper = $flags['pepper'] ? Hasher::generatePepper() : $oldPepper;
$newKeyring = Crypto::fromConfig($newKey, $newPrevious);
$newHasher = new Hasher($newPepper);
$changes = [];
if ($flags['key']) {
    $changes['APP_KEY'] = $newKey;
    $changes['APP_PREVIOUS_KEYS'] = $newPrevious;
}
if ($flags['pepper']) {
    $changes['HASH_PEPPER'] = $newPepper;
}

printf("POTVMS key rotation: database %s%s\n", $target, $dryRun ? ' (DRY RUN, nothing is written)' : '');
if ($flags['key']) {
    printf("  APP_KEY      key id %s -> %s (the old key is kept in APP_PREVIOUS_KEYS)\n", $oldKeyring->keyId(), $newKeyring->keyId());
    printf("               backup key_id %s -> %s\n", BackupService::keyFingerprint($oldKey), BackupService::keyFingerprint($newKey));
}
if ($flags['pepper']) {
    printf("  HASH_PEPPER  pepper id %s -> %s (the old pepper is discarded)\n", $oldHasher->pepperId(), $newHasher->pepperId());
}
printf("  env file     %s\n", $envPath);

/**
 * Print a rotation report (counts and row ids only, never values).
 *
 * @param array<string, mixed> $report
 */
$printReport = static function (array $report): void {
    $sections = [
        're_encrypted' => 'Re-encrypted values',
        'rehashed' => 'Recomputed lookup hashes',
        'invalidated' => 'Invalidated (cannot be recomputed under a new pepper)',
    ];
    foreach ($sections as $key => $title) {
        if ($report[$key] === []) {
            continue;
        }
        echo $title . ":\n";
        foreach ($report[$key] as $name => $count) {
            printf("  %-62s %6d\n", $name, $count);
        }
    }
    $lists = [
        'legacy' => 'Hashes with no encrypted source (left unchanged; they never match again after a pepper rotation)',
        'undecryptable' => 'Values the installed keyring cannot decrypt',
    ];
    foreach ($lists as $key => $title) {
        if ($report[$key] === []) {
            continue;
        }
        echo $title . ":\n";
        foreach ($report[$key] as $name => $ids) {
            printf("  %-62s %6d\n", $name, count($ids));
            foreach (array_slice($ids, 0, 20) as $id) {
                echo '      ' . $id . "\n";
            }
            if (count($ids) > 20) {
                echo '      ... and ' . (count($ids) - 20) . " more\n";
            }
        }
    }
};

$service = $container->get(KeyRotationService::class);

// ── Dry run ──────────────────────────────────────────────────────────────────────────
if ($dryRun) {
    try {
        $report = $service->rotate($oldKeyring, $newKeyring, $oldHasher, $newHasher, $flags['allow-legacy'], true);
    } catch (\Throwable $e) {
        $fail($e->getMessage());
    }
    $printReport($report);
    $problems = [];
    if ($report['undecryptable'] !== []) {
        $problems[] = 'some values cannot be decrypted with the installed keyring';
    }
    if ($report['blocked_by_legacy']) {
        $problems[] = $report['legacy_count'] . ' hash(es) have no encrypted source: a real run needs --allow-legacy (or rotate only --key)';
    }
    printf("DRY RUN finished in %.2f s: %s\n", $report['seconds'], $problems === [] ? 'a real run would succeed.' : 'a real run would FAIL.');
    foreach ($problems as $problem) {
        echo '  - ' . $problem . "\n";
    }
    exit($problems === [] ? 0 : 1);
}

// ── Real run ─────────────────────────────────────────────────────────────────────────
if ($flags['skip-backup'] || !$isConfiguredDatabase) {
    echo $isConfiguredDatabase ? "Backup skipped (--skip-backup).\n" : "Backup skipped: rotating a copy (--database), not the live database.\n";
} else {
    try {
        $backup = $container->get(BackupService::class)->backup();
    } catch (\Throwable $e) {
        $fail('the database backup failed, so the rotation was not started: ' . $e->getMessage()
            . ' (fix it, or use --skip-backup only if a verified backup exists).');
    }
    printf(
        "Backup verified: %s (%d tables, %d rows; key_id %s)\n",
        basename($backup['file']),
        $backup['tables'],
        $backup['rows'],
        BackupService::keyFingerprint($oldKey),
    );
}

$updater = new EnvFileUpdater();
$prepared = null;
try {
    $keys = [$oldKeyring, $newKeyring, $oldHasher, $newHasher];
    $report = $db->transaction(function () use ($service, $updater, $keys, $flags, $envPath, $changes, &$prepared): array {
        $report = $service->rotate(...$keys, allowLegacy: $flags['allow-legacy']);
        $prepared = $updater->prepare($envPath, $changes);
        echo 'New env file prepared (holds the new keys until it is moved into place): ' . $prepared . "\n";

        return $report;
    });
} catch (\Throwable $e) {
    if ($prepared !== null) {
        $updater->discard($prepared);
    }
    $fail('rotation rolled back, nothing was changed: ' . $e->getMessage());
}
try {
    $updater->install((string) $prepared, $envPath);
} catch (\Throwable $e) {
    fwrite(STDERR, 'CRITICAL: the database now uses the new keys but ' . $envPath . ' could not be replaced: ' . $e->getMessage()
        . "\nMove " . $prepared . ' over ' . $envPath . " NOW; it holds the new keys. Do not delete it.\n");
    exit(1);
}

$printReport($report);
printf("KEYS ROTATED in %.2f s; audited as security.key_rotation. %s updated.\n", $report['seconds'], $envPath);
echo "Next steps (docs/backup-restore.md section 4.1):\n"
    . "  1. php bin/smoke-test.php, then restart PHP / the web server so no process keeps the old keys.\n"
    . "  2. Take new backups now: BACKUP_FORCE=1 php bin/cron.php backup-database and backup-files.\n"
    . '  3. Escrow the new APP_KEY' . ($flags['pepper'] ? ' and HASH_PEPPER' : '') . ' from the env file (key id ' . $newKeyring->keyId()
    . ', backup key_id ' . BackupService::keyFingerprint($newKey) . ($flags['pepper'] ? ', pepper id ' . $newHasher->pepperId() : '') . ").\n";
if ($flags['pepper']) {
    echo "  4. Tell affected users: open reset/verification links and consent codes no longer work; they must request new ones.\n";
}
exit(0);
