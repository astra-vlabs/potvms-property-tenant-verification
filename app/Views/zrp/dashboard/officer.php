<?php
/**
 * ZRP officer dashboard: the officer's own requests and grants only (§5.9, FR13, FR15).
 *
 * @var array<string, int> $counts
 * @var list<array<string, mixed>> $active
 * @var list<array<string, mixed>> $expiring
 * @var list<array<string, mixed>> $recent
 * @var list<array<string, mixed>> $windows time left on each active grant, soonest end first
 * @var array{subjects: int, extensions: int} $follow_ups
 * @var int $ended_recently
 * @var list<array{status: string, label: string, value: int}> $status_rows every display status, lifecycle order
 * @var int $status_max the largest status count (the bars' common scale)
 * @var string $status_title the takeaway: how many requests are active
 * @var int $request_total
 * @var list<array<string, mixed>> $events
 * @var array<string, mixed>|null $next_end
 * @var array{rows: list<array<string, mixed>>, active: int, ended: int, extensions: int, today: string} $timeline
 *      the officer's own access windows: active grants (with any extension waiting), then those ended in 30 days
 * @var string $generated_at
 */

use App\Core\Chart;

$activeCount = count($active);
$soonCount = count($expiring);
$pendingCount = (int) $counts['pending'];
$followUps = $follow_ups['subjects'] + $follow_ups['extensions'];
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

if ($activeCount > 0) {
    // "2 grants are active; the next ends in 3 days." — the soonest end is what the officer plans around.
    $focusTitle = $plural($activeCount, 'grant is', 'grants are') . ' active'
        . ($next_end !== null ? '; ' . ($activeCount === 1 ? 'it' : 'the next') . ' ends in ' . $next_end['left_text'] . '.' : '.');
    $focusLead = $soonCount > 0
        ? $plural($soonCount, 'grant ends', 'grants end') . ' within 72 hours. If you still need access, ask for an extension from the case page before it ends.'
        : 'Open a case to see the approved scope for its approved subjects. Every view is recorded, and each tenant whose record you view is told once access ends.';
} elseif ($pendingCount > 0) {
    $focusTitle = $plural($pendingCount, 'request is', 'requests are') . ' waiting for a supervisor.';
    $focusLead = 'No subject data is shown until a supervisor of your institution approves. The decision appears on the request page.';
} else {
    $focusTitle = 'No investigative access is active.';
    $focusLead = 'Start with a request: the docket, the lawful purpose, the scope you need and the subjects. A supervisor of your institution decides it.';
}
// The access windows as timeline rows: each row opens its request (an extension row, the request it extends).
$timelineRows = array_map(static fn (array $row): array => [
    'label' => $row['label'],
    'start' => $row['start'],
    'end' => $row['end'],
    'status' => $row['status'],
    'statusLabel' => $row['statusLabel'],
    'endText' => $row['endText'],
    'note' => $row['note'],
    'href' => url('/zrp/requests/' . $row['id']),
], $timeline['rows']);
$queues = [
    [
        'label' => 'Awaiting supervisor decision',
        'hint' => 'Your requests a supervisor has not decided yet',
        'count' => $pendingCount,
        'icon' => 'inbox',
        'href' => url('/zrp/requests', ['status' => 'pending']),
    ],
    [
        'label' => 'Active grants',
        'hint' => 'Cases you can open now',
        'count' => $activeCount,
        'icon' => 'police-badge',
        'href' => url('/zrp/cases'),
    ],
    [
        'label' => 'Subject additions and extensions',
        'hint' => $followUps > 0
            ? implode(' and ', array_filter([
                $follow_ups['subjects'] > 0 ? $plural($follow_ups['subjects'], 'subject', 'subjects') : '',
                $follow_ups['extensions'] > 0 ? $plural($follow_ups['extensions'], 'extension', 'extensions') : '',
            ])) . ' waiting for a supervisor'
            : 'Asked for on an active case, waiting for a supervisor',
        'count' => $followUps,
        'icon' => 'user-check',
        'href' => url('/zrp/cases'),
    ],
    [
        'label' => 'Ended in the last 30 days',
        'hint' => 'Denied, revoked, closed or expired',
        'count' => $ended_recently,
        'icon' => 'clock',
        'href' => url('/zrp/requests'),
        'none' => 'None',
    ],
];
?>
<div class="page-header">
    <div>
        <h1>Investigative access</h1>
        <p class="muted">Supervised, scoped and time-limited access to residence records. Every view is logged.</p>
    </div>
</div>

<div class="dash">
    <section class="focus-panel span-12 ws-zrp-focus" aria-labelledby="zrp-focus-title">
        <div class="focus-copy">
            <p class="eyebrow"><?= $soonCount > 0 ? 'Access ending soon' : 'Your investigations' ?></p>
            <h2 class="focus-title" id="zrp-focus-title"><?= e($focusTitle) ?></h2>
            <p class="focus-lead"><?= e($focusLead) ?></p>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e(url('/zrp/requests/new')) ?>"><?= icon('plus') ?>New access request</a>
                <?php if ($activeCount > 0): ?>
                    <a class="btn" href="<?= e(url('/zrp/cases')) ?>">Active cases</a>
                <?php endif; ?>
            </div>
            <?php if ($request_total > 0): ?>
                <p class="kv-inline">
                    <span><strong><?= e($activeCount) ?></strong> active</span>
                    <span><strong><?= e($pendingCount) ?></strong> pending</span>
                    <span><strong><?= e($request_total) ?></strong> requests in all</span>
                </p>
            <?php endif; ?>
        </div>
        <?php if ($timelineRows !== []): ?>
            <div class="focus-media ws-zrp-focus-timeline">
                <?= Chart::timeline('Access windows', $timelineRows, [
                    'domain' => 'zrp',
                    'today' => $timeline['today'],
                    'xLabel' => 'Grant',
                    'subtitle' => 'Your grants, extensions you asked for and grants ended in the last 30 days',
                    'heading' => 'h3',
                    'id' => 'zrp-windows',
                    'class' => 'ws-zrp-windows',
                ]) ?>
            </div>
        <?php else: ?>
            <div class="focus-media"><?= illustration('role-police') ?></div>
        <?php endif; ?>
    </section>

    <section class="span-6" aria-labelledby="zrp-queues">
        <div class="section-head">
            <div>
                <h2 id="zrp-queues">Your requests at a glance</h2>
                <p class="muted">Only requests you submitted. Supervisors decide; you act on active cases.</p>
            </div>
            <a class="section-link" href="<?= e(url('/zrp/requests')) ?>">All my requests <?= icon('arrow-right') ?></a>
        </div>
        <ul class="queue-list mb-0">
            <?php foreach ($queues as $queue): ?>
                <li<?= $queue['count'] === 0 ? ' class="is-zero"' : '' ?>>
                    <a href="<?= e($queue['href']) ?>">
                        <span class="queue-icon"><?= icon($queue['icon']) ?></span>
                        <span class="queue-text"><strong><?= e($queue['label']) ?></strong><span class="queue-hint"><?= e($queue['hint']) ?></span></span>
                        <span class="queue-count"><?= $queue['count'] > 0 ? e($queue['count']) : e($queue['none'] ?? 'Clear') ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card span-6" aria-labelledby="zrp-status">
        <div class="section-head">
            <div>
                <h2 id="zrp-status"><?= e($status_title) ?></h2>
                <p class="muted"><?= $request_total > 0 ? 'All ' . e($plural($request_total, 'request', 'requests')) . ' you have submitted, by status' : 'Every request you submit appears here by status' ?></p>
            </div>
        </div>
        <?php if ($request_total === 0): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>You have not submitted any requests yet.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/zrp/requests/new')) ?>">New access request</a></div>
            </div>
        <?php else: ?>
            <?php // Each status as its own pill (colour, dot and words); the count as a plain ink bar on one scale. ?>
            <ul class="ws-zrp-status-list mb-0">
                <?php foreach ($status_rows as $row): ?>
                    <li<?= $row['value'] === 0 ? ' class="is-zero"' : '' ?>>
                        <a href="<?= e(url('/zrp/requests', ['status' => $row['status']])) ?>">
                            <span class="ws-zrp-status-name"><?php $badgeStatus = $row['status']; require __DIR__ . '/../partials/status_badge.php'; ?></span>
                            <svg class="ws-zrp-status-bar" height="8" aria-hidden="true" focusable="false">
                                <?php if ($row['value'] > 0): ?>
                                    <rect x="0" y="0" width="<?= e(round($row['value'] / max(1, $status_max) * 100, 2)) ?>%" height="8" rx="4"/>
                                <?php endif; ?>
                            </svg>
                            <span class="ws-zrp-status-count"><?= e($row['value']) ?><span class="sr-only"> <?= $row['value'] === 1 ? 'request' : 'requests' ?></span></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card span-12 ws-zrp-feed" aria-labelledby="zrp-feed">
        <div class="section-head">
            <div><h2 id="zrp-feed">Recent activity</h2><p class="muted">Your requests, last 60 days</p></div>
        </div>
        <?php if ($events === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>Nothing has happened on your requests in the last 60 days.</p>
            </div>
        <?php else: ?>
            <ol class="activity-feed mb-0 ws-zrp-feed-rows-<?= e((int) ceil(count($events) / 2)) ?>">
                <?php foreach ($events as $event): ?>
                    <li>
                        <span class="feed-icon<?= $event['tone'] !== '' ? ' ' . e($event['tone']) : '' ?>"><?= icon($event['icon']) ?></span>
                        <p class="feed-text"><strong><?= e($event['who']) ?></strong> <?= e($event['what']) ?>
                            <a class="ref" href="<?= e(url('/zrp/requests/' . $event['id'])) ?>"><?= e($event['reference']) ?></a></p>
                        <time class="feed-time" datetime="<?= e(str_replace(' ', 'T', $event['at'])) ?>"><?= e($event['ago']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
</div>

<p class="muted small">As of <?= e(format_date($generated_at, true)) ?>.</p>
