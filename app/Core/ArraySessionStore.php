<?php

declare(strict_types=1);

namespace App\Core;

/**
 * In-memory session store for tests. Keeps a registry of live session IDs so tests can
 * prove that regenerate() invalidates the old ID (TC28).
 */
final class ArraySessionStore implements SessionStore
{
    /** @var array<string, array<string, mixed>> */
    private static array $sessions = [];

    private string $id;

    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(?string $id = null)
    {
        $this->id = $id ?? bin2hex(random_bytes(16));
    }

    public function start(): void
    {
        // Strict mode: an unknown ID is not adopted; the session starts empty under a fresh ID.
        if (isset(self::$sessions[$this->id])) {
            $this->data = self::$sessions[$this->id];
        } else {
            $this->id = bin2hex(random_bytes(16));
            $this->data = [];
        }
        self::$sessions[$this->id] = &$this->data;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function regenerate(): void
    {
        $data = $this->data;
        unset(self::$sessions[$this->id]);
        $this->id = bin2hex(random_bytes(16));
        $this->data = $data;
        self::$sessions[$this->id] = &$this->data;
    }

    public function destroy(): void
    {
        unset(self::$sessions[$this->id]);
        $this->data = [];
        $this->id = bin2hex(random_bytes(16));
    }

    public function &data(): array
    {
        return $this->data;
    }

    /**
     * Whether the store still holds a session under this ID.
     */
    public static function exists(string $id): bool
    {
        return isset(self::$sessions[$id]);
    }

    /**
     * Pre-register an ID (simulates a session the server issued earlier).
     */
    public static function seed(string $id): void
    {
        self::$sessions[$id] = self::$sessions[$id] ?? [];
    }

    /**
     * Read a value from a stored session without starting it (tests only).
     */
    public static function read(string $id, string $key): mixed
    {
        return self::$sessions[$id][$key] ?? null;
    }

    /**
     * Write a value into a stored session without starting it (tests only).
     */
    public static function write(string $id, string $key, mixed $value): void
    {
        self::$sessions[$id][$key] = $value;
    }
}
