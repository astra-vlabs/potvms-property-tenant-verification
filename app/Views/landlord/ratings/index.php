<?php
/**
 * Landlord ratings (§5.10): the confirmed tenancies the institution can still rate (the focus of
 * the page), the average scores it has given, and every rating it has given.
 *
 * @var list<array<string, mixed>> $ratings   ratings given by the landlord's institution
 * @var list<array<string, mixed>> $rateable  confirmed tenancies not yet rated
 * @var array{count: int, rent_payment: float|null, property_care: float|null, lease_compliance: float|null} $averages
 * @var int $retention_months
 * @var string $as_at
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$scores = require __DIR__ . '/_scores.php';
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$short = ['rent_payment' => 'Rent', 'property_care' => 'Care', 'lease_compliance' => 'Lease'];
$period = static fn (array $row): string => format_date((string) $row['start_date']) . ' – '
    . ($row['end_date'] !== null ? format_date((string) $row['end_date']) : 'open-ended');
$next = $rateable[0] ?? null;
// The newest few tenancies to rate stay in view; the rest open on request (29 identical rows bury the page).
$shownRateable = 8;
$rateableTable = static function (array $rows) use ($badges, $period): string {
    ob_start(); ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr><th scope="col">Tenancy</th><th scope="col">Property</th><th scope="col">Tenant</th><th scope="col">Period</th><th scope="col"><span class="sr-only">Action</span></th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $tenancy): ?>
                <tr>
                    <td><span class="ref"><?= e($tenancy['reference']) ?></span></td>
                    <td><?= e(LandlordPropertyName::withUnit($tenancy['stand_number'], $tenancy['unit_label'])) ?></td>
                    <td><?= e($tenancy['tenant_name']) ?><span class="ws-ll-sub ref"><?= e($tenancy['tvms_reference']) ?></span></td>
                    <td>
                        <span class="nowrap"><?= e($period($tenancy)) ?></span>
                        <?php if ($tenancy['status'] !== 'active'): ?> <?= $badges['tenancy']((string) $tenancy['status']) ?><?php endif; ?>
                    </td>
                    <td class="text-right"><a class="btn btn-small" href="<?= e(url('/landlord/ratings/tenancies/' . $tenancy['id'])) ?>"
                           aria-label="<?= e('Rate ' . $tenancy['reference']) ?>"><?= icon('star') ?>Rate</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    return (string) ob_get_clean();
};
// Ratings given, newest first: the newest few stay in view, the rest open on request (as above).
$shownGiven = 8;
$givenTable = static function (array $rows) use ($badges, $scores, $criteria, $short, $scoreLabels): string {
    ob_start(); ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">Tenancy</th><th scope="col">Tenant</th><th scope="col">Scores</th>
                <th scope="col">Comment</th><th scope="col">Dispute</th><th scope="col"><span class="sr-only">Action</span></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $rating): ?>
                <tr>
                    <td>
                        <span class="ref"><?= e($rating['tenancy_reference']) ?></span>
                        <span class="ws-ll-sub"><?= e(LandlordPropertyName::display($rating['stand_number'])) ?> · rated <?= e(format_date((string) $rating['created_at'])) ?></span>
                        <?php if ($rating['outside_retention']): ?><span class="badge badge-muted">Outside retention</span><?php endif; ?>
                    </td>
                    <td><?= e($rating['tenant_name']) ?><span class="ws-ll-sub ref"><?= e($rating['tvms_reference']) ?></span></td>
                    <td>
                        <span class="ws-rate-pip-stack">
                            <?php foreach ($criteria as $key => $text): ?>
                                <?= $scores['pips']($short[$key] ?? $text, (int) $rating[$key], $scoreLabels[(int) $rating[$key]] ?? '') ?>
                            <?php endforeach; ?>
                        </span>
                    </td>
                    <?php // Only the states worth reading wear a pill; the resting "none" state is quiet text. ?>
                    <td><?= $rating['comment_status'] === 'none' ? '<span class="muted">No comment</span>' : $badges['comment']((string) $rating['comment_status']) ?></td>
                    <td>
                        <?= $rating['dispute_status'] === 'none' ? '<span class="muted">Not disputed</span>' : $badges['dispute']((string) $rating['dispute_status']) ?>
                        <?php if ($rating['tenant_reply'] !== null): ?><span class="ws-ll-sub">Tenant replied</span><?php endif; ?>
                    </td>
                    <td class="text-right"><a class="btn btn-small" href="<?= e(url('/landlord/ratings/' . $rating['id'])) ?>" aria-label="<?= e('View the rating of ' . $rating['tenancy_reference']) ?>">View</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    return (string) ob_get_clean();
};
?>
<div class="page-header">
    <div>
        <h1>Tenant ratings</h1>
        <p class="muted mb-0">Rate a tenant on a tenancy your institution had with them. Only tenancies the tenant confirmed can be rated, once each, and a rating cannot be edited afterwards. Tenants see every rating about them and can reply or dispute it.</p>
    </div>
</div>

<div class="dash">
    <section class="card span-12 ws-rate-summary" aria-labelledby="ll-rate-focus">
        <div class="ws-rate-summary-lead">
            <h2 class="sr-only" id="ll-rate-focus">Ratings at a glance</h2>
            <?= Chart::hero('Waiting for your rating', count($rateable), count($rateable) > 0
                ? 'Confirmed by the tenant and not yet rated by your institution'
                : 'Every confirmed tenancy has a rating', ['class' => 'ws-rate-hero']) ?>
            <p class="ws-rate-summary-text">
                <?php if ($next !== null): ?>
                    A rating is three scores from 1 to 5 and an optional short comment. The tenant sees it, can reply once and can dispute it.
                <?php else: ?>
                    New tenancies appear here once the tenant confirms them.
                <?php endif; ?>
            </p>
            <?php if ($next !== null): ?>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e(url('/landlord/ratings/tenancies/' . $next['id'])) ?>">Rate the newest tenancy <?= icon('arrow-right') ?></a>
                </div>
            <?php endif; ?>
        </div>
        <div class="ws-rate-summary-scores">
            <h3 class="ws-rate-summary-title">Scores your institution has given</h3>
            <?php if ($averages['count'] === 0): ?>
                <p class="ws-tn-quiet">No counted ratings yet. Averages appear here after your first rating.</p>
            <?php else: ?>
                <div class="meter-list">
                    <?php foreach ($criteria as $key => $text): ?>
                        <?php $avg = (float) $averages[$key]; ?>
                        <?= Chart::meter($text, $avg, 5, [
                            'valueText' => number_format($avg, 1) . ' / 5',
                            'hint' => 'Average of ' . $plural($averages['count'], 'counted rating', 'counted ratings'),
                            'decimals' => 0,
                            'id' => 'll-rate-avg-' . str_replace('_', '-', $key),
                        ]) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card span-12 ws-rate-list" aria-labelledby="ll-rateable">
        <div class="section-head">
            <div>
                <h2 id="ll-rateable">Tenancies you can rate</h2>
                <p class="muted">Newest first. Each can be rated once.</p>
            </div>
            <span class="ws-ll-count"><?= e(count($rateable)) ?><span class="sr-only"> <?= count($rateable) === 1 ? 'tenancy' : 'tenancies' ?></span></span>
        </div>
        <?php if ($rateable === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No confirmed tenancies are waiting for a rating.</p>
            </div>
        <?php else: ?>
            <?= $rateableTable(array_slice($rateable, 0, $shownRateable)) ?>
            <?php if (count($rateable) > $shownRateable): ?>
                <details class="details-flush ws-rate-fold">
                    <summary>Show <?= e(count($rateable) - $shownRateable) ?> older <?= count($rateable) - $shownRateable === 1 ? 'tenancy' : 'tenancies' ?> to rate</summary>
                    <?= $rateableTable(array_slice($rateable, $shownRateable)) ?>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="card span-12 ws-rate-list" aria-labelledby="ll-given">
        <div class="section-head">
            <div>
                <h2 id="ll-given">Ratings given by your institution</h2>
                <p class="muted">Newest first. Scores are 1 (very poor) to 5 (excellent).</p>
            </div>
            <span class="ws-ll-count"><?= e(count($ratings)) ?><span class="sr-only"> <?= count($ratings) === 1 ? 'rating' : 'ratings' ?></span></span>
        </div>
        <?php if ($ratings === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>Your institution has not rated any tenancies yet.</p>
            </div>
        <?php else: ?>
            <?= $givenTable(array_slice($ratings, 0, $shownGiven)) ?>
            <?php if (count($ratings) > $shownGiven): ?>
                <details class="details-flush ws-rate-fold">
                    <summary>Show <?= e(count($ratings) - $shownGiven) ?> older <?= count($ratings) - $shownGiven === 1 ? 'rating' : 'ratings' ?></summary>
                    <?= $givenTable(array_slice($ratings, $shownGiven)) ?>
                </details>
            <?php endif; ?>
        <?php endif; ?>
        <p class="muted small mt-1 mb-0">Ratings older than <?= e($retention_months) ?> months are no longer counted in tenant-lookup summaries. As at <?= e(format_date($as_at, true)) ?>.</p>
    </section>
</div>
