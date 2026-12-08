<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Read-only configuration tree with dot-notation access.
 */
final class Config
{
    /**
     * @param array<string, mixed> $items
     */
    public function __construct(private readonly array $items)
    {
    }

    /**
     * Load config/config.php, which itself merges the git-ignored config/env.php secrets file.
     */
    public static function load(string $configDir): self
    {
        /** @var array<string, mixed> $items */
        $items = require $configDir . '/config.php';

        return new self($items);
    }

    /**
     * Value at a dot-separated path, or the default when any segment is missing.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Value that must exist; throws when absent so misconfiguration fails loudly at startup.
     */
    public function require(string $key): mixed
    {
        $value = $this->get($key);
        if ($value === null || $value === '') {
            throw new \RuntimeException("Missing required configuration value: {$key}");
        }

        return $value;
    }
}
