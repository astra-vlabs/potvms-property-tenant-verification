<?php
/**
 * Every rating about the signed-in tenant (§5.10): first what other landlords can see (the average
 * scores of the ratings that count in a lookup summary), then one card per rating with its three
 * criterion scores as meters and the landlord's comment as a quote.
 *
 * @var list<array<string, mixed>> $ratings   every rating about the signed-in tenant, newest first
 * @var array{count: int, rent_payment: float|null, property_care: float|null, lease_compliance: float|null} $averages
 * @var int $retention_months
 * @var string $as_at
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$scores = require dirname(__DIR__, 2) . '/landlord/ratings/_scores.php';
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
?>
<div class="page-header">
    <div>
        <h1>Ratings about you</h1>
        <p class="muted mb-0">Landlords can rate a tenancy you confirmed with them. You see every rating about you, can add your side of the story, and can dispute a rating you believe is unfair.</p>
    </div>
</div>

<?php if ($ratings === []): ?>
    <div class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No landlord has rated you yet. A landlord can rate a tenancy only after you have confirmed it.</p>
        </div>
    </div>
<?php else: ?>
<div class="dash">
    <section class="card span-12 ws-rate-summary" aria-labelledby="tn-rate-summary">
        <div class="ws-rate-summary-lead">
            <h2 class="sr-only" id="tn-rate-summary">Your ratings at a glance</h2>
            <?= Chart::hero(count($ratings) === 1 ? 'Rating about you' : 'Ratings about you', count($ratings), $averages['count'] === count($ratings)
                ? 'All of them count in the summary other landlords see'
                : $plural($averages['count'], 'counts', 'count') . ' in the summary other landlords see', ['class' => 'ws-rate-hero']) ?>
            <p class="ws-rate-summary-text">Another landlord who looks you up sees only these averages and how many ratings there are: never a comment, and never who rated you. Disputed ratings are left out of the averages until they are resolved.</p>
        </div>
        <div class="ws-rate-summary-scores">
            <h3 class="ws-rate-summary-title">What other landlords see</h3>
            <?php if ($averages['count'] === 0): ?>
                <p class="ws-tn-quiet">No rating counts in lookup summaries at the moment.</p>
            <?php else: ?>
                <div class="meter-list mb-0">
                    <?php foreach ($criteria as $key => $text): ?>
                        <?php $avg = (float) $averages[$key]; ?>
                        <?= Chart::meter($text, $avg, 5, [
                            'valueText' => number_format($avg, 1) . ' / 5',
                            'hint' => 'Average of ' . $plural($averages['count'], 'counted rating', 'counted ratings'),
                            'decimals' => 0,
                            'id' => 'tn-rate-avg-' . str_replace('_', '-', $key),
                        ]) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="span-12" aria-labelledby="tn-ratings">
        <div class="section-head">
            <div>
                <h2 id="tn-ratings">Every rating about you</h2>
                <p class="muted">Newest first. Scores are 1 (very poor) to 5 (excellent).</p>
            </div>
            <span class="ws-tn-count"><?= e(count($ratings)) ?><span class="sr-only"> <?= count($ratings) === 1 ? 'rating' : 'ratings' ?></span></span>
        </div>
        <ul class="ws-rate-cards">
            <?php foreach ($ratings as $rating): ?>
                <?php $id = 'tn-rating-' . substr(hash('sha256', (string) $rating['id']), 0, 10); ?>
                <li class="card ws-rate-card" aria-labelledby="<?= e($id) ?>">
                    <div class="ws-rate-card-head">
                        <div>
                            <h3 class="ws-rate-card-title" id="<?= e($id) ?>"><?= e($rating['institution_name']) ?></h3>
                            <p class="ws-rate-card-where">
                                Rated <?= e(format_date((string) $rating['created_at'])) ?> ·
                                <?= e(LandlordPropertyName::withUnit($rating['stand_number'], $rating['unit_label'] ?? null)) ?> ·
                                <span class="ref"><?= e($rating['tenancy_reference']) ?></span>
                            </p>
                        </div>
                        <p class="ws-rate-card-avg"><strong><?= e(number_format((float) $rating['average'], 1)) ?></strong><span>average of 5</span></p>
                    </div>
                    <div class="ws-rate-card-body">
                        <div class="meter-list mb-0">
                            <?= $scores['meters']($rating, $criteria, $scoreLabels, $id) ?>
                        </div>
                        <div class="ws-rate-card-comment">
                            <?php if ($rating['comment'] !== null): ?>
                                <figure class="ws-rate-quote">
                                    <blockquote><p><?= e($rating['comment']) ?></p></blockquote>
                                    <figcaption>The landlord's comment · <?= $badges['comment']((string) $rating['comment_status']) ?></figcaption>
                                </figure>
                            <?php else: ?>
                                <p class="ws-tn-quiet">
                                    <?= $rating['comment_status'] === 'removed' ? 'The comment was removed by a moderator.' : 'The landlord gave scores only.' ?>
                                    <?= $badges['comment']((string) $rating['comment_status']) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="ws-rate-card-foot">
                        <p class="ws-rate-card-state">
                            <?= $badges['dispute']((string) $rating['dispute_status']) ?>
                            <?php if ($rating['tenant_reply'] !== null): ?><span class="badge badge-plain">You replied</span><?php endif; ?>
                            <?php if ($rating['outside_retention']): ?><span class="badge badge-muted">Outside retention</span><?php endif; ?>
                        </p>
                        <?php $canAct = $rating['tenant_reply'] === null || $rating['dispute_status'] === 'none'; ?>
                        <a class="btn btn-small" href="<?= e(url('/tenant/ratings/' . $rating['id'])) ?>"
                           aria-label="<?= e(($canAct ? 'View, reply to or dispute the rating from ' : 'View the rating from ') . $rating['institution_name']) ?>">
                            <?= $canAct ? 'View, reply or dispute' : 'View' ?> <?= icon('arrow-right') ?>
                        </a>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="muted small mt-1 mb-0">Ratings older than <?= e($retention_months) ?> months, and ratings removed after a dispute, are left out of the summary other landlords see. As at <?= e(format_date($as_at, true)) ?>.</p>
    </section>
</div>
<?php endif; ?>
