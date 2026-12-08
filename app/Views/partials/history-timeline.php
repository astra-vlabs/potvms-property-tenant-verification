<?php
/**
 * The reusable history timeline (new-upgrade/LOOKUPS-PLAN.md; styles: workspace.css §G `ws-lk-*`). A vertical rail,
 * newest first: the period on the left (from, to, how long), an icon node on the rail, and the event itself on the
 * right (its kind, a headline, a status pill, a few facts and, for a household, its people). In a narrow block the
 * period moves above the event. The events come from App\Services\Lookups\Timeline; this partial renders only their
 * keys, so what a role may see is decided by its service, never here.
 *
 * @var list<array<string, mixed>> $timeline
 * @var string $timelineLabel accessible name of the list
 * @var string|null $timelineEmpty sentence when there is nothing to show
 */

$timelineEmpty ??= 'Nothing on record.';
$when = static function (array $event): array {
    $from = $event['from'] !== null ? format_date((string) $event['from']) : '—';
    if ($event['point']) {
        return [$from, null];
    }
    if ($event['state'] === 'upcoming') {
        return ['From ' . $from, null];
    }

    return [$from, $event['to'] !== null ? format_date((string) $event['to']) : 'Now'];
};
?>
<?php if ($timeline === []): ?>
    <p class="ws-lk-empty"><?= icon('info') ?><span><?= e($timelineEmpty) ?></span></p>
<?php else: ?>
    <ol class="ws-lk-timeline" aria-label="<?= e($timelineLabel) ?>">
        <?php foreach ($timeline as $event): ?>
            <?php [$from, $to] = $when($event); ?>
            <li class="ws-lk-event is-<?= e($event['state']) ?> ws-lk-kind-<?= e($event['kind']) ?>"<?= $event['state'] === 'current' ? ' aria-current="true"' : '' ?>>
                <p class="ws-lk-when">
                    <span class="ws-lk-from"><?= e($from) ?></span>
                    <?php if ($to !== null): ?><span class="ws-lk-to"><span class="sr-only">to </span><?= e($to) ?></span><?php endif; ?>
                    <?php if ($event['duration'] !== null): ?><span class="ws-lk-span"><?= e($event['duration']) ?></span><?php endif; ?>
                </p>
                <span class="ws-lk-node" aria-hidden="true"><?= icon((string) $event['icon']) ?></span>
                <div class="ws-lk-body">
                    <p class="ws-lk-kind"><?= e($event['label']) ?></p>
                    <div class="ws-lk-head">
                        <h3 class="ws-lk-title"><?= e($event['title']) ?></h3>
                        <?php if ($event['badge'] !== null): ?>
                            <?= status_badge((string) $event['badge'][0], (string) $event['badge'][1], $event['badge'][2] ?? null) ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($event['facts'] !== []): ?>
                        <dl class="ws-lk-facts">
                            <?php foreach ($event['facts'] as $fact): ?>
                                <div><dt><?= e($fact[0]) ?></dt><dd<?= ($fact[2] ?? false) ? ' class="ref"' : '' ?>><?= e($fact[1]) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($event['people'] !== []): ?>
                        <ul class="ws-lk-people" aria-label="Members of this household">
                            <?php foreach ($event['people'] as $person): ?>
                                <li class="is-<?= e($person['state']) ?>">
                                    <span class="ws-lk-person"><?= e($person['name'] ?? $person['role']) ?></span>
                                    <?php if ($person['name'] !== null): ?><span class="ws-lk-role"><?= e($person['role']) ?></span><?php endif; ?>
                                    <span class="ws-lk-period"><?= e($person['period']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
