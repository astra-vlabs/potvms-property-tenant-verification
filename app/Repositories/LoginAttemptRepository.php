<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Rate-limit counters (login_attempts table): one row per counted attempt.
 */
final class LoginAttemptRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function add(string $bucket, string $keyHash, string $ip): void
    {
        $this->db->run(
            'INSERT INTO login_attempts (bucket, key_hash, ip_address, attempted_at) VALUES (?, ?, ?, NOW())',
            [$bucket, $keyHash, $ip],
        );
    }

    /**
     * Attempts for a key within the last $windowSeconds.
     */
    public function countSince(string $bucket, string $keyHash, int $windowSeconds): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM login_attempts
              WHERE bucket = ? AND key_hash = ? AND attempted_at > NOW() - INTERVAL ? SECOND',
            [$bucket, $keyHash, $windowSeconds],
        );
    }

    /**
     * Seconds until the oldest attempt in the window falls out of it.
     */
    public function secondsUntilRelease(string $bucket, string $keyHash, int $windowSeconds): int
    {
        $value = $this->db->fetchValue(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(), MIN(attempted_at) + INTERVAL ? SECOND)
               FROM login_attempts
              WHERE bucket = ? AND key_hash = ? AND attempted_at > NOW() - INTERVAL ? SECOND',
            [$windowSeconds, $bucket, $keyHash, $windowSeconds],
        );

        return max(1, (int) $value);
    }

    /**
     * Clear a key after a successful login.
     */
    public function clear(string $bucket, string $keyHash): void
    {
        $this->db->run('DELETE FROM login_attempts WHERE bucket = ? AND key_hash = ?', [$bucket, $keyHash]);
    }

    /**
     * Remove rows older than a day (cron housekeeping).
     */
    public function prune(): int
    {
        return $this->db->run('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY')->rowCount();
    }
}
