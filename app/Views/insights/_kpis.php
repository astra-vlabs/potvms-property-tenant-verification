<?php
/**
 * The KPI row of an insights page. A suppressed figure (null) never shows a value: "<5" with "Fewer than 5: not
 * shown" under it, or "–" with "Hidden to protect a smaller group" when the coordinated suppression hid it (a
 * figure of 5 or more that would let a smaller area be worked out by subtraction), or "–" when there is nothing to
 * measure. Included, not rendered alone.
 *
 * @var list<array{label: string, value: int|float|null, reason?: string|null, hint?: string, suffix?: string, decimals?: int}> $kpis
 */

use App\Core\Chart;
use App\Services\Analytics\SuppressionPolicy;

?>
<div class="kpi-row span-12" aria-label="Key figures">
    <?php foreach ($kpis as $kpi): ?>
        <?php if ($kpi['value'] === null): ?>
            <?php $reason = $kpi['reason'] ?? 'primary'; ?>
            <?= Chart::statTile($kpi['label'], $reason === 'primary' ? SuppressionPolicy::SHORT : '–', [
                'hint' => match ($reason) {
                    'secondary' => SuppressionPolicy::WITHHELD,
                    'missing' => SuppressionPolicy::MISSING,
                    'none' => 'Nothing to measure here',
                    default => SuppressionPolicy::LABEL . ': not shown',
                },
                'zero' => true,
            ]) ?>
        <?php else: ?>
            <?php $decimals = (int) ($kpi['decimals'] ?? 0); ?>
            <?= Chart::statTile($kpi['label'], round((float) $kpi['value'], $decimals), [
                'suffix' => (string) ($kpi['suffix'] ?? ''),
                'hint' => (string) ($kpi['hint'] ?? ''),
            ]) ?>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
