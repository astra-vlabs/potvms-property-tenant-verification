<?php

declare(strict_types=1);

/*
 * Demo data for development and the defence. Runs database/seeds/NN_*.php in name order; each
 * file returns `function (App\Core\Container $c): void` and must be idempotent (skip rows
 * that already exist). Refused in production.
 *
 *   php database/seed.php
 *   php database/migrate.php --fresh --seed      rebuild from scratch (dev only)
 *
 * Every demo account's password is printed at the end.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;
use App\Core\RequestContext;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
if ($container->get(Config::class)->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to seed demo data in production.\n");
    exit(1);
}
$container->get(RequestContext::class)->setCli('seed');

$db = $container->get(Database::class);
require_once __DIR__ . '/seeds/DemoSeed.php';
foreach (glob(__DIR__ . '/seeds/[0-9][0-9]_*.php') ?: [] as $file) {
    $seed = require $file;
    $db->transaction(static fn () => $seed($container));
    echo '  seeded   ' . basename($file) . "\n";
}

echo "\nDemo password for every seeded account: " . DemoSeed::PASSWORD . "\n";
echo "Sign in with the email and the matching role, e.g. admin@potvms.test as Platform administrator.\n";
