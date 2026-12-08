<?php

declare(strict_types=1);

/*
 * Migration runner: applies database/migrations/NNN_*.sql in order and records each file
 * (with its checksum) in the `migrations` table. Never edit an applied migration; add a new one.
 * An edited applied migration is detected by checksum and reported as an error.
 *
 *   php database/migrate.php                  apply pending migrations
 *   php database/migrate.php --status         list applied / pending
 *   php database/migrate.php --create-database  create the database first if missing (dev)
 *   php database/migrate.php --fresh          DROP ALL TABLES and re-migrate (refused in production)
 *   php database/migrate.php --seed           run database/seed.php afterwards
 *
 * Set APP_ENV=testing to target the test database.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\MigrationRunner;

$options = array_flip(array_slice($argv, 1));
$config = require dirname(__DIR__) . '/config/config.php';
$db = $config['database'];

try {
    if (isset($options['--create-database']) || isset($options['--fresh'])) {
        MigrationRunner::createDatabaseIfMissing($db);
    }
    $runner = new MigrationRunner(MigrationRunner::connect($db), __DIR__ . '/migrations');

    if (isset($options['--status'])) {
        foreach ($runner->status() as $file => $state) {
            printf("  %-8s %s\n", $state, $file);
        }
        exit(0);
    }

    if (isset($options['--fresh'])) {
        if ($config['app']['env'] === 'production') {
            fwrite(STDERR, "Refusing to run --fresh in production.\n");
            exit(1);
        }
        $runner->dropAllTables();
        echo "Dropped all tables in {$db['name']}.\n";
    }

    $applied = $runner->migrate(static function (string $file): void {
        echo "  applied  {$file}\n";
    });
    echo $applied === 0 ? "Nothing to migrate.\n" : "Applied {$applied} migration(s) to {$db['name']}.\n";

    if (isset($options['--seed'])) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/seed.php'), $code);
        exit($code);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
