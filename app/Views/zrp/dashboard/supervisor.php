<?php
/**
 * ZRP supervisor dashboard: decisions waiting and oversight of the supervisor's own institution
 * (§5.9, FR14, FR16). A supervisor never decides their own request, so "waiting for your
 * decision" leaves out requests they submitted.
 *
 * @var list<array<string, mixed>> $pending first five pending requests
 * @var int $pending_count
 * @var int $grant_count
 * @var list<array<string, mixed>> $expiring
 * @var int $approval_count
 * @var int $flag_count
 * @var int $urgent_flag_count
 * @var int $decidable_count
 * @var int $own_pending_count
 * @var int $urgent_pending_count
 * @var string|null $oldest_wait
 * @var list<array<string, mixed>> $windows
 * @var array<string, int> $notices
 * @var array<string, mixed> $monthly labels, granted, pending, revoked, denied, range, total, title
 * @var list<array<string, mixed>> $events
 * @var array{rows: list<array<string, mixed>>, active: int, ended: int, extensions: int, today: string} $timeline
 *      the institution's access windows: active grants (with any extension waiting), then those ended in 30 days
 * @var string $generated_at
 */

use App\Core\Chart;

$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$waitingNotices = (int) $notices['scheduled'] + (int) $notices['deferred'];
$needsYou = $decidable_count > 0;
$focusLead = $needsYou
    ? 'The oldest has waited ' . $oldest_wait . '.'
        . ($urgent_pending_count > 0 ? ' ' . $plural($urgent_pending_count, 'is', 'are') . ' flagged urgent.' : '')
        . ' Approve the full scope, narrow the scope or the expiry, or deny with a reason.'
    : 'New requests from your officers appear here as soon as they are submitted. Grants, follow-ups and notices are below.';
// The access windows as timeline rows: a grant opens its request; an extension waiting opens the approvals page.
$timelineRows = array_map(static fn (array $row): array => [
    'label' => $row['label'],
    'start' => $row['start'],
    'end' => $row['end'],
    'status' => $row['status'],
    'statusLabel' => $row['statusLabel'],
    'endText' => $row['endText'],
    'note' => $row['note'],
    'href' => $row['kind'] === 'extension' ? url('/zrp/approvals') . '#extension-requests' : url('/zrp/requests/' . $row['id']),
], $timeline['rows']);
$timelineLead = $timeline['active'] === 0
    ? 'No grant is active now.'
    : $plural($timeline['active'], 'grant is', 'grants are') . ' active'
        . ($timeline['extensions'] > 0 ? ', ' . $plural($timeline['extensions'], 'extension waits', 'extensions wait') . ' for a decision' : '')
        . '.';
// One attention row at most: the decisions if any wait, otherwise the follow-ups, otherwise urgent flags.
$attention = match (true) {
    $decidable_count > 0 => 'decide',
    $approval_count > 0 => 'approvals',
    $urgent_flag_count > 0 => 'flags',
    default => null,
};
$queues = [
    [
        'label' => 'Awaiting your decision',
        'hint' => $own_pending_count > 0
            ? 'Urgent first. ' . ($own_pending_count === 1 ? '1 of yours waits' : $own_pending_count . ' of yours wait') . ' for another supervisor'
            : 'Requests from your officers, urgent first',
        'count' => $decidable_count,
        'icon' => 'inbox',
        'href' => url('/zrp/review'),
        'attention' => $attention === 'decide',
    ],
    [
        'label' => 'Extensions and subject additions',
        'hint' => 'On active grants; each needs a supervisor',
        'count' => $approval_count,
        'icon' => 'user-check',
        'href' => url('/zrp/approvals'),
        'attention' => $attention === 'approvals',
    ],
    [
        'label' => 'Open flags',
        'hint' => $urgent_flag_count > 0 ? $plural($urgent_flag_count, 'urgent flag', 'urgent flags') . ' raised by officers' : 'Raised by officers on their cases',
        'count' => $flag_count,
        'icon' => 'flag',
        'href' => url('/zrp/approvals'),
        'attention' => $attention === 'flags',
    ],
    [
        'label' => 'Tenant notices not yet sent',
        'hint' => $waitingNotices > 0
            ? $notices['scheduled'] . ' scheduled, ' . $notices['deferred'] . ' deferred. A notice can be deferred, never cancelled.'
            : 'Sent automatically after access ends',
        'count' => $waitingNotices,
        'icon' => 'bell',
        'href' => url('/zrp/notices'),
        'attention' => false,
        'none' => 'None',
    ],
];
?>
<div class="page-header">
    <div>
        <h1>Investigative access oversight</h1>
        <p class="muted">Decide, narrow, deny or revoke investigative access for your institution. You can never decide your own request.</p>
    </div>
</div>

<div class="dash">
    <section class="focus-panel span-12 ws-zrp-focus<?= $needsYou ? '' : ' focus-panel-canvas' ?>" aria-labelledby="zrp-focus-title">
        <div class="focus-copy">
            <p class="eyebrow"><?= $needsYou ? 'Needs your decision' : 'All clear' ?></p>
            <h2 class="focus-title" id="zrp-focus-title">
                <?= e($needsYou
                    ? $plural($decidable_count, 'request is', 'requests are') . ' waiting for your decision.'
                    : 'No requests are waiting for your decision.') ?>
            </h2>
            <p class="focus-lead"><?= e($focusLead) ?></p>
            <div class="actions">
                <?php if ($needsYou): ?>
                    <a class="btn btn-primary" href="<?= e(url('/zrp/review')) ?>">Review requests <?= icon('arrow-right') ?></a>
                <?php endif; ?>
                <a class="btn" href="<?= e(url('/zrp/grants')) ?>">Active grants</a>
                <?php // Stage 7 (network-zrp): every grant as the contract answers for it, with live countdowns. ?>
                <a class="btn" href="<?= e(url('/zrp/monitor')) ?>"><?= icon('clock') ?>Grant monitor</a>
            </div>
            <p class="kv-inline">
                <span><strong><?= e($grant_count) ?></strong> active <?= $grant_count === 1 ? 'grant' : 'grants' ?></span>
                <span><strong><?= e(count($expiring)) ?></strong> ending within 72 hours</span>
            </p>
        </div>
        <div class="focus-media"><?= illustration('feature-audit') ?></div>
    </section>

    <section class="span-12" aria-label="Access windows">
        <?= Chart::timeline('Access windows', $timelineRows, [
            'domain' => 'zrp',
            'today' => $timeline['today'],
            'xLabel' => 'Grant',
            'subtitle' => $timelineLead . ' Your institution\'s grants, and those ended in the last 30 days.',
            'summary' => ['value' => $timeline['active'], 'label' => $timeline['active'] === 1 ? 'grant active now' : 'grants active now'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'zrp-windows',
            'class' => 'ws-zrp-windows',
            'empty' => 'No active grants in your institution. A grant shows here from its approval until 30 days after it ends.',
        ]) ?>
    </section>

    <section class="span-6" aria-labelledby="zrp-queues">
        <div class="section-head">
            <div>
                <h2 id="zrp-queues">Decisions and follow-ups</h2>
                <p class="muted">Your institution only. A clear queue needs nothing from you.</p>
            </div>
        </div>
        <ul class="queue-list mb-0">
            <?php foreach ($queues as $queue): ?>
                <?php $state = $queue['count'] === 0 ? 'is-zero' : ($queue['attention'] ? 'is-attention' : ''); ?>
                <li<?= $state !== '' ? ' class="' . e($state) . '"' : '' ?>>
                    <a href="<?= e($queue['href']) ?>">
                        <span class="queue-icon"><?= icon($queue['icon']) ?></span>
                        <span class="queue-text"><strong><?= e($queue['label']) ?></strong><span class="queue-hint"><?= e($queue['hint']) ?></span></span>
                        <span class="queue-count"><?= $queue['count'] > 0 ? e($queue['count']) : e($queue['none'] ?? 'Clear') ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="span-6" aria-label="Requests by month">
        <?php
        // Stacking order Granted, Pending, Denied, Revoked. A denial gave no access, so it is the neutral
        // grey; a revocation withdrew access, the deep red. Green can then only ever touch gold, grey or the
        // deep red (CVD ΔE 15.2), never the vermilion it cannot be told apart from (ΔE 5.9), even in a
        // month with nothing pending.
        ?>
        <?= Chart::stacked($monthly['title'], $monthly['labels'], [
            ['name' => 'Granted', 'status' => 'good', 'values' => $monthly['granted']],
            ['name' => 'Pending', 'status' => 'warning', 'values' => $monthly['pending']],
            ['name' => 'Denied', 'values' => $monthly['denied']],
            ['name' => 'Revoked', 'status' => 'critical', 'values' => $monthly['revoked']],
        ], [
            'status' => true,
            'orientation' => 'vertical',
            'subtitle' => 'Submitted by your officers, ' . $monthly['range'] . ', by outcome',
            'summary' => ['value' => $monthly['total'], 'label' => 'requests in 6 months'],
            'xLabel' => 'Month',
            'height' => 200,
            'partial' => true,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'zrp-monthly',
            'empty' => 'No requests in the last 6 months.',
        ]) ?>
    </section>

    <section class="card span-12 ws-zrp-feed" aria-labelledby="zrp-feed">
        <div class="section-head">
            <div><h2 id="zrp-feed">Recent activity</h2><p class="muted">Your institution's requests, last 60 days</p></div>
        </div>
        <?php if ($events === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>Nothing has happened on your institution's requests in the last 60 days.</p>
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
