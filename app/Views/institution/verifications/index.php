<?php
/**
 * Institution verifier: this institution's verification history (never another institution's).
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var string|null $outcome
 * @var list<string> $outcomes
 * @var \App\Core\AuthUser $user
 */

use App\Core\Chart;
use App\Services\Dashboards\InstitutionCheckLabels;

// The same words as the dashboard, the reports and the verify result.
$lookupText = InstitutionCheckLabels::LOOKUPS;
$outcomeName = static fn (string $value): string => InstitutionCheckLabels::OUTCOMES[$value] ?? label($value);
?>
<div class="page-header">
    <div>
        <h1>Verification history</h1>
        <p class="muted">
            <?= e(Chart::number($total)) ?> <?= $total === 1 ? 'check' : 'checks' ?><?= $outcome !== null ? ' with this outcome' : '' ?>
            by <?= e($user->institutionName) ?>, newest first.
        </p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(url('/institution/verify')) ?>">Verify a certificate <?= icon('arrow-right') ?></a>
    </div>
</div>

<?php // One click per outcome: chips (links) that keep the ?outcome= filter, in the dashboard's and the reports' words. ?>
<div class="toolbar">
    <nav class="chip-group" aria-label="Filter checks by outcome">
        <a class="chip" href="<?= e(url('/institution/verifications')) ?>"<?= $outcome === null ? ' aria-current="true"' : '' ?>>All outcomes</a>
        <?php foreach ($outcomes as $value): ?>
            <a class="chip" href="<?= e(url('/institution/verifications', ['outcome' => $value])) ?>"<?= $outcome === $value ? ' aria-current="true"' : '' ?>><?= e($outcomeName($value)) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<section class="card" aria-labelledby="history-title">
    <div class="section-head">
        <div>
            <h2 id="history-title"><?= $outcome !== null ? e($outcomeName($outcome)) : 'All checks' ?></h2>
            <p class="muted">Newest first<?= $total > $per_page ? ', ' . e($per_page) . ' per page' : '' ?>. Checks that found nothing are listed too.</p>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration($outcome !== null ? 'empty-search' : 'empty-inbox') ?></div>
            <p>No verification records match.<?= $outcome !== null ? ' Try all outcomes.' : ' Every check your institution makes is listed here.' ?></p>
            <div class="actions">
                <?php if ($outcome !== null): ?>
                    <a class="btn btn-small" href="<?= e(url('/institution/verifications')) ?>">Show all outcomes</a>
                <?php else: ?>
                    <a class="btn btn-small" href="<?= e(url('/institution/verify')) ?>">Verify a certificate</a>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Date and time</th>
                    <th scope="col">Certificate</th>
                    <th scope="col">Lookup</th>
                    <th scope="col">Purpose</th>
                    <th scope="col">Outcome</th>
                    <th scope="col">Checked by</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="ref"><?= e($row['reference']) ?></td>
                        <td class="nowrap"><?= e(format_date($row['created_at'], true)) ?></td>
                        <td class="ref"><?= e($row['certificate_reference'] ?? '—') ?></td>
                        <td><?= e($lookupText[$row['lookup_type']] ?? label($row['lookup_type'])) ?></td>
                        <td><?= e($row['purpose_label']) ?><?= $row['purpose_text'] !== null ? ': ' . e($row['purpose_text']) : '' ?></td>
                        <td><?= status_badge('outcome', $row['outcome'], InstitutionCheckLabels::checkText($row['outcome'], $row['lookup_type'])) ?></td>
                        <td class="nowrap"><?= e($row['requester_name']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $perPage = $per_page;
    $path = '/institution/verifications';
    $query = $outcome !== null ? ['outcome' => $outcome] : [];
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>
