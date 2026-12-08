<?php
/**
 * The period bar above every dated report (§5.12): preset range chips — plain links that keep the
 * report's other filters — and a custom From / To form. One filter row scopes every chart and table
 * below it. Hidden from the printout (the report line underneath states the period).
 *
 * The presets are whole days ending yesterday, the window the dashboards use. "Include today so far"
 * moves the same range on by one day so it ends today; pressed again it goes back to whole days.
 *
 * @var string $barPath   the report's path, e.g. '/admin/reports'
 * @var array{from: string, to: string, start: string, end: string, days: int} $range
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var array{label: string, from: string, to: string, active: bool}|null $todaySwitch
 * @var array<string, string>|null $barKeep   other query parameters the preset links keep
 * @var callable|null $barFields  echoes extra filter fields inside the form (before the button)
 */
$barKeep ??= [];
$barFields ??= null;
$todaySwitch ??= null;
$barError = static fn (string $name): string => error($name) !== null ? 'field has-error' : 'field';
?>
<div class="ws-rpt-bar<?= $barFields !== null ? ' ws-rpt-bar-wide' : '' ?>">
    <div class="ws-rpt-periods">
        <nav class="chip-group ws-rpt-presets" aria-label="Report period">
            <?php foreach ($presets as $preset): ?>
                <a class="chip<?= $preset['active'] ? ' is-active' : '' ?>"<?= $preset['active'] ? ' aria-current="true"' : '' ?>
                   href="<?= e(url($barPath, ['from' => $preset['from'], 'to' => $preset['to']] + $barKeep)) ?>"><?= e($preset['label']) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($todaySwitch !== null): ?>
            <a class="ws-rpt-today<?= $todaySwitch['active'] ? ' is-on' : '' ?>"
               href="<?= e(url($barPath, ['from' => $todaySwitch['from'], 'to' => $todaySwitch['to']] + $barKeep)) ?>"
               title="<?= e($todaySwitch['active'] ? 'Show whole days only, ending yesterday' : 'Move the range on by one day, to end with today so far') ?>">
                <span class="ws-rpt-today-box" aria-hidden="true"><?= $todaySwitch['active'] ? icon('check') : '' ?></span>
                <span><?= e($todaySwitch['label']) ?><span class="sr-only"><?= $todaySwitch['active'] ? ' (on)' : ' (off)' ?></span></span>
            </a>
        <?php endif; ?>
    </div>
    <form method="get" action="<?= e(url($barPath)) ?>" class="filters ws-rpt-dates" novalidate>
        <div class="<?= e($barError('from')) ?>">
            <label for="from">From</label>
            <input id="from" name="from" type="date" value="<?= e($range['from']) ?>">
        </div>
        <div class="<?= e($barError('to')) ?>">
            <label for="to">To</label>
            <input id="to" name="to" type="date" value="<?= e($range['to']) ?>">
        </div>
        <?php if ($barFields !== null) {
            $barFields();
        } ?>
        <button type="submit" class="btn">Update</button>
    </form>
</div>
