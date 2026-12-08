<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Repositories\SettingsRepository;

/**
 * Platform settings (settings table), falling back to config.php `defaults`.
 *
 *   $days = $settings->int('certificate_validity_days');
 */
final class Settings
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function __construct(private readonly SettingsRepository $repository, private readonly Config $config)
    {
    }

    public function int(string $key): int
    {
        $value = $this->cache[$key] ??= $this->repository->get($key);
        if ($value === null) {
            $default = $this->config->get('defaults.' . $key);
            if ($default === null) {
                throw new \LogicException("Unknown setting: {$key}");
            }

            return (int) $default;
        }

        return (int) $value;
    }

    /**
     * Forget cached values (after the admin edits settings).
     */
    public function refresh(): void
    {
        $this->cache = [];
    }
}
