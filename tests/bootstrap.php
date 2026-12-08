<?php

declare(strict_types=1);

/*
 * PHPUnit bootstrap: target the test database and apply any pending migrations.
 * Tables are never dropped here (other test runs may be using the database); each feature
 * test runs inside a transaction that is rolled back.
 */

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\MigrationRunner;

$config = require dirname(__DIR__) . '/config/config.php';
MigrationRunner::createDatabaseIfMissing($config['database']);
(new MigrationRunner(MigrationRunner::connect($config['database']), dirname(__DIR__) . '/database/migrations'))->migrate();
