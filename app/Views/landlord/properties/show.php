<?php
/**
 * One property, as its managing landlord sees it (§5.3): the property as a record, the state of
 * every lettable space today (LandlordPortfolioService), its newest tenancies and the management
 * history. Every figure is the landlord's own institution's.
 *
 * @var array<string, mixed> $property
 * @var string $address
 * @var list<array<string, mixed>> $units
 * @var list<array<string, mixed>> $history
 * @var array<string, int> $tenancy_counts
 * @var int $open_tenancies
 * @var list<array{label: string, kind: string, state: string, next_start: string|null, tenancies: int}> $spaces
 * @var array{lettable: int, occupied: int} $space_summary
 * @var list<array<string, mixed>> $tenancies  newest first (no tenant names)
 * @var string $retrieved_at
 * @var array<string, mixed>|null $onChain  where the property stands on chain (PropertyChainService::landlordPanel),
 *      null while the chain layer is off
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$base = '/landlord/properties/' . $property['id'];
$isMulti = $property['occupancy_type'] === 'multi';
$endorsement = (string) $property['endorsement_status'];
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$edge = ['endorsed' => 'is-valid', 'pending' => 'is-expired', 'rejected' => 'is-revoked'][$endorsement] ?? '';
$endorsementText = ['pending' => 'Awaiting endorsement', 'rejected' => 'Not endorsed'][$endorsement] ?? null;
// A space's state in words, as a tenancy-coloured badge (icon dot + word; colour never alone).
$spaceBadge = static fn (array $space): string => match ($space['state']) {
    'occupied' => status_badge('tenancy', 'active', 'Occupied'),
    'disputed' => status_badge('tenancy', 'disputed', 'Disputed'),
    'upcoming' => '<span class="badge badge-info">Starts ' . e(format_date((string) $space['next_start'])) . '</span>',
    'invited' => status_badge('tenancy', 'awaiting_tenant_confirmation', 'Invitation open'),
    'inactive' => status_badge('tenancy', 'ended', 'Inactive'),
    default => status_badge('tenancy', 'rejected', 'Vacant'),
};
$statusOrder = ['active', 'awaiting_tenant_confirmation', 'disputed', 'draft', 'ended', 'terminated', 'rejected'];
$onChain ??= null;
?>
<div class="page-header">
    <div>
        <h1>Property</h1>
        <p class="muted mb-0"><?= e($property['city']) ?><?= $property['locality'] !== null ? ' · ' . e($property['locality']) : '' ?> · <?= e(label($property['property_type'])) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies/new', ['property' => $property['id']])) ?>">New tenancy</a>
        <?php if ($isMulti): ?>
            <a class="btn" href="<?= e(url($base . '/units')) ?>">Manage units</a>
        <?php endif; ?>
        <a class="btn btn-primary" href="<?= e(url($base . '/edit')) ?>"><?= $endorsement === 'rejected' ? 'Correct and resubmit' : 'Edit' ?></a>
    </div>
</div>

<?php if ($onChain !== null): ?>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
<?php endif; ?>
<?php if ($endorsement === 'rejected'): ?>
    <div class="alert alert-error" role="status">
        <strong>Not endorsed.</strong>
        <?php if ($property['endorsement_note'] !== null): ?>Reviewer's note: <?= e($property['endorsement_note']) ?>.<?php endif; ?>
        Correct the details and save to resubmit. Certificates cannot be issued until the property is endorsed.
    </div>
<?php elseif ($endorsement === 'pending'): ?>
    <div class="alert alert-info" role="status">
        Awaiting council endorsement. Certificates of residence cannot be issued for this property until it is endorsed.
        <?php if ($property['endorsement_note'] !== null): ?><br><span class="small">Previous decision note: <?= e($property['endorsement_note']) ?></span><?php endif; ?>
    </div>
<?php endif; ?>

<div class="dash">
    <section class="record-hero <?= e($edge) ?> span-12 ws-ll-record" aria-labelledby="ll-prop-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain"><?= $isMulti ? 'Multi-occupancy property, let per unit' : 'Single-occupancy property' ?></p>
            <div class="record-head">
                <p class="record-ref" id="ll-prop-ref"><?= e(LandlordPropertyName::display($property['stand_number'])) ?></p>
                <?= status_badge('endorsement', $endorsement, $endorsementText ?? null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Stand/cadastre number</dt><dd class="ref"><?= e($property['stand_number']) ?></dd></div>
                <div><dt>Street address</dt><dd><?= e($address) ?></dd></div>
                <div><dt>City/town</dt><dd><?= e($property['city']) ?><?= $property['locality'] !== null ? ', ' . e($property['locality']) : '' ?><?= ($property['ward'] ?? null) !== null ? ' · ' . e($property['ward']) : '' ?></dd></div>
                <div><dt>Property type</dt><dd><?= e(label($property['property_type'])) ?></dd></div>
                <div><dt>Managed by</dt><dd><?= e($property['institution_name']) ?></dd></div>
                <div><dt>Registered</dt><dd><?= e(format_date($property['created_at'])) ?></dd></div>
                <div>
                    <dt>Endorsement</dt>
                    <dd><?= e($endorsementText ?? label($endorsement)) ?><?php if ($property['endorsed_at'] !== null): ?>, <?= e(format_date($property['endorsed_at'])) ?><?php endif; ?></dd>
                </div>
                <?php if ($endorsement === 'endorsed' && $property['endorsement_note'] !== null): ?>
                    <div class="record-fact-prose"><dt>Endorsement note</dt><dd><?= e($property['endorsement_note']) ?></dd></div>
                <?php endif; ?>
            </dl>
            <?php if ($space_summary['lettable'] > 0): ?>
                <div class="ws-ll-record-meter">
                    <?= Chart::meter('Occupancy today', $space_summary['occupied'], $space_summary['lettable'], ($space_summary['occupied'] > 0 ? [
                        'status' => 'good',
                        'statusLabel' => $space_summary['occupied'] === $space_summary['lettable'] ? 'Full' : 'Occupied',
                    ] : []) + [
                        'unit' => $space_summary['lettable'] === 1 ? 'space' : 'spaces',
                        'hint' => $space_summary['occupied'] . ' of ' . $plural($space_summary['lettable'], 'lettable space', 'lettable spaces') . ' with a tenant living there',
                        'id' => 'll-prop-occupancy',
                    ]) ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="record-media"><?= illustration('portfolio-occupancy') ?></div>
    </section>

    <?php if ($onChain !== null): ?>
        <?php require __DIR__ . '/_chain.php'; ?>
    <?php endif; ?>

    <section class="card span-7" aria-labelledby="ll-spaces">
        <div class="section-head">
            <div>
                <h2 id="ll-spaces"><?= $isMulti ? 'Units today' : 'The property today' ?></h2>
                <p class="muted">
                    <?php if ($isMulti): ?>
                        <?= e($plural(count($spaces), 'unit', 'units')) ?>; a shared unit is one space however many tenants share it.
                    <?php else: ?>
                        Let as a whole: one lettable space.
                    <?php endif; ?>
                </p>
            </div>
            <?php if ($isMulti): ?>
                <a class="section-link" href="<?= e(url($base . '/units')) ?>">Add or change units <?= icon('arrow-right') ?></a>
            <?php endif; ?>
        </div>
        <?php if ($spaces === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>No units yet. Add the flats, rooms or cottages that are let separately.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url($base . '/units')) ?>">Add units</a></div>
            </div>
        <?php else: ?>
            <ul class="ws-ll-spaces" aria-label="Lettable spaces">
                <?php foreach ($spaces as $space): ?>
                    <li class="ws-ll-space is-<?= e($space['state']) ?>">
                        <span class="ws-ll-space-label"><?= e($space['label']) ?></span>
                        <span class="ws-ll-space-kind"><?= e($space['kind'] === 'shared' ? 'Shared unit' : ($space['kind'] === 'single' && $isMulti ? 'Single unit' : 'Whole property')) ?></span>
                        <?= $spaceBadge($space) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card span-5" aria-labelledby="ll-prop-tenancies">
        <div class="section-head">
            <div>
                <h2 id="ll-prop-tenancies">Tenancies</h2>
                <p class="muted"><?= e($open_tenancies) ?> open (draft, awaiting confirmation, active or disputed).</p>
            </div>
        </div>
        <?php if ($tenancy_counts === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No tenancies have been recorded for this property.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/tenancies/new', ['property' => $property['id']])) ?>">Record a tenancy</a></div>
            </div>
        <?php else: ?>
            <ul class="ws-ll-counts">
                <?php foreach ($statusOrder as $status): ?>
                    <?php if (($tenancy_counts[$status] ?? 0) > 0): ?>
                        <li>
                            <?= status_badge('tenancy', $status) ?>
                            <a href="<?= e(url('/landlord/tenancies', ['status' => $status, 'property' => $property['id']])) ?>"><?= e(Chart::number($tenancy_counts[$status])) ?></a>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
            <a class="section-link" href="<?= e(url('/landlord/tenancies', ['property' => $property['id']])) ?>">All tenancies of this property <?= icon('arrow-right') ?></a>
        <?php endif; ?>
    </section>

    <?php if ($tenancies !== []): ?>
        <section class="card span-12" aria-labelledby="ll-prop-recent">
            <div class="section-head">
                <div>
                    <h2 id="ll-prop-recent">Newest tenancies</h2>
                    <p class="muted">The <?= e(count($tenancies)) ?> most recent by start date.</p>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Reference</th>
                        <?php if ($isMulti): ?><th scope="col">Unit</th><?php endif; ?>
                        <th scope="col">Period</th>
                        <th scope="col">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tenancies as $row): ?>
                        <?php $until = $row['moved_out_on'] ?? $row['end_date']; ?>
                        <tr>
                            <td><a class="ref" href="<?= e(url('/landlord/tenancies/' . $row['id'])) ?>"><?= e($row['reference']) ?></a></td>
                            <?php if ($isMulti): ?><td><?= e($row['unit_label'] ?? '—') ?></td><?php endif; ?>
                            <td class="nowrap"><?= e(format_date($row['start_date'])) ?> – <?= $until !== null ? e(format_date($until)) : 'open-ended' ?></td>
                            <td>
                                <?php if ((int) $row['upcoming'] === 1 && in_array($row['status'], ['active', 'disputed'], true)): ?>
                                    <span class="badge badge-info">Starts <?= e(format_date($row['start_date'])) ?></span>
                                <?php else: ?>
                                    <?= status_badge('tenancy', (string) $row['status']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <section class="card span-12" aria-labelledby="ll-prop-history">
        <div class="section-head">
            <div>
                <h2 id="ll-prop-history">Management history</h2>
                <p class="muted">Every period of management is kept; a transfer closes the old period rather than overwriting it.</p>
            </div>
        </div>
        <ol class="timeline mb-0">
            <?php foreach (array_reverse($history) as $period): ?>
                <li>
                    <strong>
                        <?php if ($period['institution_name'] !== null): ?>
                            <?= e($period['institution_name']) ?>
                        <?php else: ?>
                            Another <?= e(str_replace('_', ' ', (string) $period['institution_type'])) ?>
                        <?php endif; ?>
                    </strong>
                    <?php if ($period['to_date'] === null): ?><span class="badge badge-info">Current</span><?php endif; ?>
                    <div class="when">
                        <?= e(format_date($period['from_date'])) ?> – <?= $period['to_date'] !== null ? e(format_date($period['to_date'])) : 'present' ?>
                    </div>
                    <?php if ($period['reason'] !== null && $period['is_current_user_institution']): ?>
                        <div class="small muted"><?= e($period['reason']) ?></div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
</div>

<p class="muted small">Reference <span class="ref"><?= e($property['stand_number']) ?></span> · retrieved <?= e(format_date($retrieved_at, true)) ?> · this view was logged.</p>
