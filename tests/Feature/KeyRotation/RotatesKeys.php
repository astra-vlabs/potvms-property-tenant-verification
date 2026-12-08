<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\Config;
use App\Core\Container;
use App\Core\Crypto;
use App\Core\Hasher;
use App\Core\RequestContext;
use App\Services\KeyRotationService;

/**
 * Helpers for key rotation feature tests (used by FeatureTestCase subclasses): the installed
 * test keys, fresh keys to rotate to, the service wired to the test's database connection, and
 * a switch that makes every simulated request run with the rotated keys, as the application
 * does once bin/rotate-keys.php has rewritten env.php.
 */
trait RotatesKeys
{
    /** Keys the simulated requests use; null = the installed (config) keys. */
    private ?Crypto $appCrypto = null;

    private ?Hasher $appHasher = null;

    /**
     * Like FeatureTestCase::container(), with the rotated keys when useKeys() was called.
     */
    protected function container(): Container
    {
        $container = parent::container();
        if ($this->appCrypto !== null) {
            $container->instance(Crypto::class, $this->appCrypto);
        }
        if ($this->appHasher !== null) {
            $container->instance(Hasher::class, $this->appHasher);
        }

        return $container;
    }

    /**
     * Run the following simulated requests with these keys (null = the installed keys).
     */
    protected function useKeys(?Crypto $crypto, ?Hasher $hasher): void
    {
        $this->appCrypto = $crypto;
        $this->appHasher = $hasher;
    }

    protected function config(): Config
    {
        return $this->factory->container->get(Config::class);
    }

    /**
     * The installed keyring (APP_KEY + APP_PREVIOUS_KEYS of the test configuration).
     */
    protected function installedKeyring(): Crypto
    {
        return Crypto::fromConfig((string) $this->config()->get('app.key'), (array) $this->config()->get('app.previous_keys', []));
    }

    protected function installedRawKey(): string
    {
        return Crypto::decodeConfigKey((string) $this->config()->get('app.key'));
    }

    protected function installedHasher(): Hasher
    {
        return new Hasher((string) $this->config()->get('app.hash_pepper'));
    }

    /**
     * A new keyring as bin/rotate-keys.php builds it: a fresh key, the installed keys retired.
     *
     * @return array{0: Crypto, 1: string} [keyring, raw new key]
     */
    protected function freshKeyring(): array
    {
        $raw = random_bytes(32);
        $retired = array_map(
            static fn (string $k): string => Crypto::decodeConfigKey($k),
            [...(array) $this->config()->get('app.previous_keys', []), (string) $this->config()->get('app.key')],
        );

        return [new Crypto($raw, $retired), $raw];
    }

    protected function rotationService(): KeyRotationService
    {
        $container = parent::container();
        $container->get(RequestContext::class)->setCli('key-rotation-test');

        return $container->get(KeyRotationService::class);
    }
}
