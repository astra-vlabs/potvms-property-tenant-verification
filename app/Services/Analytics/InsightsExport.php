<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The rows of an insight dashboard's CSV export, collected while the dashboard is built, so the file holds
 * exactly the figures the page shows, suppressed the same way (TC46): a suppressed figure is written as
 * "Fewer than 5", never as its value.
 */
final class InsightsExport
{
    /** @var list<list<string>> */
    private array $rows = [];

    /**
     * One figure: section, area, measure and the value as the page shows it.
     */
    public function add(
        string $section,
        string $area,
        string $measure,
        int|float|null $value,
        int $decimals = 0,
        string $suffix = '',
        ?string $reason = null,
    ): void {
        $this->rows[] = [$section, $area, $measure, SuppressionPolicy::text($value, $decimals, $suffix, $reason)];
    }

    /**
     * A figure that is not a number (e.g. "Not enough data").
     */
    public function addText(string $section, string $area, string $measure, string $text): void
    {
        $this->rows[] = [$section, $area, $measure, $text];
    }

    /**
     * @return list<list<string>>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public const HEADER = ['Section', 'Area', 'Measure', 'Value'];
}
