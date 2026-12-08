<?php

declare(strict_types=1);

/*
 * Docker only: wait until the settings file exists and MariaDB accepts the app's login
 * (up to 3 minutes), so no role starts before the database is ready.
 */

$envFile = (string) getenv('POTVMS_ENV_FILE');
for ($attempt = 1; $attempt <= 90; $attempt++) {
    if ($envFile !== '' && is_file($envFile)) {
        /** @var array<string, mixed> $env */
        $env = require $envFile;
        try {
            new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', (string) $env['DB_HOST'], (int) $env['DB_PORT']),
                (string) $env['DB_USER'],
                (string) $env['DB_PASSWORD'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
            );
            exit(0);
        } catch (PDOException) {
            // not ready yet
        }
    }
    if ($attempt === 1 || $attempt % 10 === 0) {
        echo "Waiting for the database…\n";
    }
    sleep(2);
}

fwrite(STDERR, "The database did not become ready in time.\n");
exit(1);
