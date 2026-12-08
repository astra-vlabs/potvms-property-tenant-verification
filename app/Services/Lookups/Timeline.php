<?php

declare(strict_types=1);

namespace App\Services\Lookups;

/**
 * The one shape every lookup history is rendered in (app/Views/partials/history-timeline.php): a list of events,
 * newest first. Services build the events from what their gate allows and nothing else; the partial never reads
 * anything but these keys.
 *
 *   kind       tenancy | household | certificate | proof | management | endorsement | let | vacant | registered
 *   icon       an icons.svg symbol
 *   label      the kind in words ("Tenancy", "Household membership"…)
 *   title      the headline (an address, a city, a household reference…)
 *   from, to   'Y-m-d' dates; to null = still running ("now"); a point event has from only and 'point' => true
 *   state      current | past | upcoming
 *   duration   in words, or null
 *   badge      [domain, status, text|null] for status_badge(), or null
 *   facts      list of [label, value, mono?]
 *   people     list of ['name' => ?string, 'role' => string, 'period' => string, 'state' => current|past]
 */
final class Timeline
{
    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public static function event(array $event): array
    {
        return $event + [
            'icon' => 'clock',
            'label' => '',
            'title' => '',
            'from' => null,
            'to' => null,
            'point' => false,
            'state' => 'past',
            'duration' => null,
            'badge' => null,
            'facts' => [],
            'people' => [],
        ];
    }

    /**
     * Newest first: current events lead, then by start date descending.
     *
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public static function sort(array $events): array
    {
        $rank = ['upcoming' => 0, 'current' => 1, 'past' => 2];
        usort($events, static function (array $a, array $b) use ($rank): int {
            $byState = ($rank[$a['state']] ?? 2) <=> ($rank[$b['state']] ?? 2);

            return $byState !== 0 ? $byState : strcmp((string) $b['from'], (string) $a['from']);
        });

        return $events;
    }
}
