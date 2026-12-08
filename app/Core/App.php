<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Process-wide access point to the container and configuration.
 *
 * Only bootstrap code, view helpers and CLI entry points should use this; controllers,
 * services and repositories receive their dependencies through their constructors.
 */
final class App
{
    private static ?Container $container = null;

    /**
     * Install the container for this process (called once by bootstrap).
     */
    public static function setContainer(Container $container): void
    {
        self::$container = $container;
    }

    /**
     * The container for this process.
     */
    public static function container(): Container
    {
        if (self::$container === null) {
            throw new \LogicException('Application has not been bootstrapped.');
        }

        return self::$container;
    }

    /**
     * Read a configuration value using dot notation, e.g. App::config('session.idle_timeout').
     */
    public static function config(string $key, mixed $default = null): mixed
    {
        return self::container()->get(Config::class)->get($key, $default);
    }
}
