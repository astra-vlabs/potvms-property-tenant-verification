<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Backing storage for Session. NativeSessionStore in production, ArraySessionStore in tests.
 */
interface SessionStore
{
    public function start(): void;

    public function id(): string;

    /**
     * Issue a new session ID and destroy the data stored under the old one (anti-fixation).
     */
    public function regenerate(): void;

    /**
     * Destroy all session data and the session itself.
     */
    public function destroy(): void;

    /**
     * @return array<string, mixed>
     */
    public function &data(): array;
}
