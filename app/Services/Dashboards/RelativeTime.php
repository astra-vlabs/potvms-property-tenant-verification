<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use DateTimeImmutable;

/**
 * Short relative times for activity feeds ("12 min ago", "3 h ago", "Yesterday", "3 days ago",
 * then the date), and durations for grant windows ("2 days", "5 hours"). Pure formatting: the
 * dashboard services pass the strings to the views, which never compute them.
 */
final class RelativeTime
{
    public static function ago(string $datetime, DateTimeImmutable $now): string
    {
        $then = new DateTimeImmutable($datetime);
        $seconds = $now->getTimestamp() - $then->getTimestamp();
        if ($seconds < 60) {
            return $seconds < -60 ? $then->format('j M, H:i') : 'Just now';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min ago';
        }
        $days = (int) $now->setTime(0, 0)->diff($then->setTime(0, 0))->days;
        if ($days === 0) {
            return intdiv($seconds, 3600) . ' h ago';
        }
        if ($days === 1) {
            return 'Yesterday';
        }
        if ($days < 7) {
            return $days . ' days ago';
        }

        return $then->format($then->format('Y') === $now->format('Y') ? 'j M' : 'j M Y');
    }

    /**
     * A duration in words, rounded down to the largest unit: "3 days", "1 day", "5 hours", "40 minutes".
     */
    public static function span(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds >= 86400) {
            $n = intdiv($seconds, 86400);

            return $n . ($n === 1 ? ' day' : ' days');
        }
        if ($seconds >= 3600) {
            $n = intdiv($seconds, 3600);

            return $n . ($n === 1 ? ' hour' : ' hours');
        }
        $n = max(1, intdiv($seconds, 60));

        return $n . ($n === 1 ? ' minute' : ' minutes');
    }
}
