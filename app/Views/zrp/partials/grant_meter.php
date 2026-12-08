<?php
/**
 * The time left on one active grant, as a meter (§5.9). The headline is the time left in words
 * ("5 days left"); the bar is the part of that grant's own window still open, in whole days (whole
 * hours in its last day), so assistive technology hears "36%, 5 of 14 days"; the foot names the
 * window and when it ends. A grant ending within 72 hours carries the warning status and its label.
 *
 * @var array{value: int, max: int, unit: string, left_text: string, window_text: string, soon: bool} $meterWindow
 * @var string      $meterLabel  what the meter measures ("Time left", or the grant's reference in a list)
 * @var string      $meterHint   the foot line (window and end)
 * @var string|null $meterClass  extra class for the meter
 */

use App\Core\Chart;

?><?= Chart::meter($meterLabel, $meterWindow['value'], $meterWindow['max'], array_filter([
    'unit' => $meterWindow['unit'],
    'valueText' => $meterWindow['left_text'] . ' left',
    'hint' => $meterHint,
    'status' => $meterWindow['soon'] ? 'warning' : null,
    'statusLabel' => $meterWindow['soon'] ? 'Ends within 72 hours' : null,
    'class' => $meterClass ?? null,
], static fn ($v): bool => $v !== null)) ?>
