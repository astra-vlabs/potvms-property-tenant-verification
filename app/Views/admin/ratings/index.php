<?php
/**
 * @var list<array<string, mixed>> $pending   ratings whose comment awaits moderation
 * @var list<array<string, mixed>> $disputes  ratings with an open dispute
 * @var list<array<string, mixed>> $recent    recently moderated or resolved ratings
 * @var string $as_at
 */

use App\Core\Chart;

$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
?>
<div class="page-header">
    <div>
        <h1>Rating moderation</h1>
        <p class="muted">Review landlord comments before they can be shown, and decide disputes raised by tenants. Scores themselves can never be edited.</p>
    </div>
</div>

<div class="kpi-row">
    <?= Chart::statTile('Comments awaiting moderation', count($pending), [
        'icon' => 'star',
        'hint' => $pending !== [] ? 'hidden until approved' : 'nothing to moderate',
        'attention' => $disputes === [],
    ]) ?>
    <?= Chart::statTile('Open disputes', count($disputes), [
        'icon' => 'flag',
        'hint' => $disputes !== [] ? 'left out of averages until decided' : 'none open',
        'attention' => true,
    ]) ?>
</div>

<section class="card" aria-labelledby="ratings-pending">
    <div class="section-head"><div><h2 id="ratings-pending">Comments awaiting moderation</h2><p class="muted">A landlord's comment is shown only after a moderator approves it.</p></div></div>
    <?php if ($pending === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No comments are waiting.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>Submitted</th><th>Landlord</th><th>Tenant</th><th>Comment</th><th><span class="sr-only">Action</span></th></tr>
                </thead>
                <tbody>
                <?php foreach ($pending as $rating): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date((string) $rating['created_at'], true)) ?></td>
                        <td><?= e($rating['institution_name']) ?><br><span class="ref muted small"><?= e($rating['tenancy_reference']) ?></span></td>
                        <td><?= e($rating['tenant_name']) ?><br><span class="ref muted small"><?= e($rating['tvms_reference']) ?></span></td>
                        <td><?= e($rating['comment']) ?></td>
                        <td class="text-right"><a class="btn btn-small btn-primary" href="<?= e(url('/admin/ratings/' . $rating['id'])) ?>">Review</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="ratings-disputes">
    <div class="section-head"><div><h2 id="ratings-disputes">Open disputes</h2><p class="muted">Scores are rent payment / property care / lease compliance, out of 5.</p></div></div>
    <?php if ($disputes === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No open disputes.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>Disputed</th><th>Landlord</th><th>Tenant</th><th>Scores</th><th>Tenant's reason</th><th><span class="sr-only">Action</span></th></tr>
                </thead>
                <tbody>
                <?php foreach ($disputes as $rating): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date((string) $rating['disputed_at'], true)) ?></td>
                        <td><?= e($rating['institution_name']) ?><br><span class="ref muted small"><?= e($rating['tenancy_reference']) ?></span></td>
                        <td><?= e($rating['tenant_name']) ?><br><span class="ref muted small"><?= e($rating['tvms_reference']) ?></span></td>
                        <td class="nowrap"><?= e($rating['rent_payment'] . ' / ' . $rating['property_care'] . ' / ' . $rating['lease_compliance']) ?></td>
                        <td><?= e($rating['dispute_reason']) ?></td>
                        <td class="text-right"><a class="btn btn-small btn-primary" href="<?= e(url('/admin/ratings/' . $rating['id'])) ?>">Decide</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="ratings-recent">
    <div class="section-head"><div><h2 id="ratings-recent">Recent decisions</h2></div></div>
    <?php if ($recent === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>No moderation decisions yet.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>Tenancy</th><th>Landlord</th><th>Comment</th><th>Dispute</th><th><span class="sr-only">Action</span></th></tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $rating): ?>
                    <tr>
                        <td><span class="ref"><?= e($rating['tenancy_reference']) ?></span></td>
                        <td><?= e($rating['institution_name']) ?></td>
                        <td><?= $badges['comment']((string) $rating['comment_status']) ?></td>
                        <td><?= $badges['dispute']((string) $rating['dispute_status']) ?></td>
                        <td class="text-right"><a class="btn btn-small" href="<?= e(url('/admin/ratings/' . $rating['id'])) ?>">View</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="muted small mt-1 mb-0">As at <?= e(format_date($as_at, true)) ?>.</p>
</section>
