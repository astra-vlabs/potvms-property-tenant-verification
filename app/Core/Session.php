<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Session facade: typed access, flash data, login/logout bookkeeping and server-side
 * idle and absolute timeouts.
 */
final class Session
{
    private const KEY_USER = '_user_id';
    private const KEY_SESSION_VERSION = '_session_version';
    private const KEY_CREATED = '_created_at';
    private const KEY_LAST_ACTIVITY = '_last_activity';
    private const KEY_FLASH_NEW = '_flash_new';
    private const KEY_FLASH_OLD = '_flash_old';

    private bool $started = false;

    /** @var (callable(): int)|null */
    private $clock;

    public function __construct(private readonly SessionStore $store, private readonly Config $config)
    {
    }

    /**
     * Override the clock (tests only), e.g. to simulate idle expiry.
     *
     * @param callable(): int $clock returns a UNIX timestamp
     */
    public function setClock(callable $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * Start the session, age flash data and enforce idle/absolute timeouts.
     *
     * @return bool false when an authenticated session had expired and was cleared
     */
    public function start(): bool
    {
        if ($this->started) {
            return true;
        }
        $this->store->start();
        $this->started = true;

        $data = &$this->store->data();
        $now = $this->now();

        // Flash data survives exactly one subsequent request.
        $data[self::KEY_FLASH_OLD] = $data[self::KEY_FLASH_NEW] ?? [];
        $data[self::KEY_FLASH_NEW] = [];

        $expired = false;
        if (isset($data[self::KEY_USER])) {
            $idle = (int) $this->config->get('session.idle_timeout', 1800);
            $absolute = (int) $this->config->get('session.absolute_timeout', 28800);
            $lastActivity = (int) ($data[self::KEY_LAST_ACTIVITY] ?? 0);
            $created = (int) ($data[self::KEY_CREATED] ?? 0);
            if ($now - $lastActivity > $idle || $now - $created > $absolute) {
                $this->invalidate();
                $expired = true;
            }
        }
        if (!isset($data[self::KEY_CREATED])) {
            $data[self::KEY_CREATED] = $now;
        }
        $data[self::KEY_LAST_ACTIVITY] = $now;

        return !$expired;
    }

    public function id(): string
    {
        return $this->store->id();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $data = &$this->store->data();

        return $data[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $data = &$this->store->data();
        $data[$key] = $value;
    }

    public function forget(string $key): void
    {
        $data = &$this->store->data();
        unset($data[$key]);
    }

    /**
     * Store a value for the next request only (status messages, old input, validation errors).
     */
    public function flash(string $key, mixed $value): void
    {
        $data = &$this->store->data();
        $data[self::KEY_FLASH_NEW][$key] = $value;
    }

    /**
     * Read flash data set by the previous request (or earlier in this one).
     */
    public function getFlash(string $key, mixed $default = null): mixed
    {
        $data = &$this->store->data();

        return $data[self::KEY_FLASH_NEW][$key] ?? $data[self::KEY_FLASH_OLD][$key] ?? $default;
    }

    /**
     * Read flash data and remove it at once, so it is used exactly once even within its request.
     */
    public function pullFlash(string $key, mixed $default = null): mixed
    {
        $data = &$this->store->data();
        $value = $data[self::KEY_FLASH_NEW][$key] ?? $data[self::KEY_FLASH_OLD][$key] ?? $default;
        unset($data[self::KEY_FLASH_NEW][$key], $data[self::KEY_FLASH_OLD][$key]);

        return $value;
    }

    /**
     * Bind the session to a user. Regenerates the ID first so a pre-login ID is never reused (TC28).
     */
    public function login(string $userId, int $sessionVersion): void
    {
        $this->store->regenerate();
        $data = &$this->store->data();
        $keepFlash = $data[self::KEY_FLASH_NEW] ?? [];
        $data = [
            self::KEY_USER => $userId,
            self::KEY_SESSION_VERSION => $sessionVersion,
            self::KEY_CREATED => $this->now(),
            self::KEY_LAST_ACTIVITY => $this->now(),
            self::KEY_FLASH_NEW => $keepFlash,
            self::KEY_FLASH_OLD => [],
        ];
    }

    /**
     * Regenerate the ID on privilege change without logging out.
     */
    public function regenerate(): void
    {
        $this->store->regenerate();
    }

    public function userId(): ?string
    {
        $id = $this->get(self::KEY_USER);

        return is_string($id) ? $id : null;
    }

    public function sessionVersion(): int
    {
        return (int) $this->get(self::KEY_SESSION_VERSION, 0);
    }

    /**
     * Log out: destroy all data and the session ID, then start a clean anonymous session.
     */
    public function invalidate(): void
    {
        $this->store->destroy();
        $this->store->start();
        $data = &$this->store->data();
        $data = [
            self::KEY_CREATED => $this->now(),
            self::KEY_LAST_ACTIVITY => $this->now(),
            self::KEY_FLASH_NEW => [],
            self::KEY_FLASH_OLD => [],
        ];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
