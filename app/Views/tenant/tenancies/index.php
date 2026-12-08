<?php
/**
 * All of the tenant's tenancies (§5.4 "tenancy history", §5.5): invitations waiting for the
 * tenant first, then where the tenant has lived as a timeline (the same rail as the dashboard),
 * then every tenancy a landlord has recorded, including declined ones.
 *
 * @var list<array<string, mixed>> $rows    TenancyRepository::forTenant rows, newest first
 * @var bool $hasProfile
 * @var string $retrievedAt
 * @var list<array<string, mixed>> $places  confirmed tenancies, oldest first (TenantDashboardService::tenancies)
 * @var int $pastCount
 */

use App\Services\Dashboards\LandlordPropertyName;

$month = static fn (?string $date): string => $date === null ? '' : date('M Y', strtotime($date));
$name = static fn (array $row): string => LandlordPropertyName::withUnit((string) $row['stand_number'], $row['unit_label'] ?? null);
$invitations = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'awaiting_tenant_confirmation'));
$counts = array_count_values(array_column($places, 'state'));
?>
<div class="page-header">
    <div>
        <h1>My tenancies</h1>
        <p class="muted mb-0">
            Tenancies your landlords have recorded for you. Confirm an invitation only if you live (or will live)
            at that property. Retrieved <?= e(format_date($retrievedAt, true)) ?>.
        </p>
    </div>
</div>

<?php if (!$hasProfile): ?>
    <div class="alert alert-warning" role="status">
        Your identity profile is not set up yet. <a href="<?= e(url('/tenant/profile')) ?>">Complete your profile</a> so landlords can invite you.
    </div>
<?php elseif ($rows === []): ?>
    <div class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-search') ?></div>
            <p>No tenancies yet. Ask your landlord to create one and invite you by your POTVMS reference or national ID.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/tenant/profile')) ?>">Find your POTVMS reference</a></div>
        </div>
    </div>
<?php else: ?>
<div class="dash">
    <?php if ($invitations !== []): ?>
        <section class="card span-12 ws-tn-invites" aria-labelledby="tn-invites">
            <div class="section-head">
                <div>
                    <h2 id="tn-invites"><?= count($invitations) === 1 ? 'An invitation is waiting for you' : count($invitations) . ' invitations are waiting for you' ?></h2>
                    <p class="muted">Confirm only if you live, or will live, there. Decline an invitation that is not yours.</p>
                </div>
            </div>
            <ul class="ws-tn-homes">
                <?php foreach ($invitations as $row): ?>
                    <li>
                        <span class="ws-tn-invite-icon"><?= icon('mail') ?></span>
                        <span class="ws-tn-home-where"><strong><?= e($name($row)) ?>, <?= e($row['city']) ?></strong>
                            <span class="ws-tn-sub"><?= e($row['landlord_institution_name']) ?> · from <?= e(format_date($row['start_date'])) ?></span></span>
                        <a class="btn btn-primary btn-small" href="<?= e(url('/tenant/tenancies/' . $row['id'])) ?>"
                           aria-label="<?= e('Review invitation ' . $row['reference']) ?>">Review <?= icon('arrow-right') ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <section class="card span-12 ws-tn-places" aria-labelledby="tn-places">
        <div class="section-head">
            <div>
                <h2 id="tn-places">Where you've lived</h2>
                <p class="kv-inline">
                    <span><strong><?= e($counts['current'] ?? 0) ?></strong> current</span>
                    <span><strong><?= e($counts['upcoming'] ?? 0) ?></strong> upcoming</span>
                    <span><strong><?= e($pastCount) ?></strong> past</span>
                </p>
            </div>
        </div>
        <?php if ($places === []): ?>
            <p class="ws-tn-quiet">No confirmed tenancy yet. A home appears here after you confirm your landlord's invitation.</p>
        <?php else: ?>
            <ol class="timeline-rail ws-tn-rail" aria-label="Your homes, oldest first">
                <?php foreach ($places as $place): ?>
                    <?php
                    $until = $place['until'] !== null ? $month($place['until']) : 'now';
                    [$class, $when] = match ($place['state']) {
                        'past' => ['is-done', $month($place['start_date']) . ' – ' . $until],
                        'upcoming' => ['', 'Starts ' . format_date($place['start_date'])],
                        default => ['is-current', 'Since ' . $month($place['start_date'])],
                    };
                    ?>
                    <li<?= $class !== '' ? ' class="' . e($class) . '"' : '' ?><?= $place['state'] === 'current' ? ' aria-current="step"' : '' ?>>
                        <span class="rail-label"><?= e($name($place)) ?></span>
                        <span class="rail-date"><?= e($when) ?> · <?= e($place['city']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php $now = array_values(array_filter($places, static fn (array $p): bool => $p['state'] !== 'past')); ?>
            <?php if ($now !== []): ?>
                <h3 class="ws-tn-subhead">Living now and moving in</h3>
                <ul class="ws-tn-homes">
                    <?php foreach (array_reverse($now) as $place): ?>
                        <li>
                            <a class="ref" href="<?= e(url('/tenant/tenancies/' . $place['id'])) ?>"><?= e($place['reference']) ?></a>
                            <span class="ws-tn-home-where"><?= e($name($place)) ?>, <?= e($place['city']) ?> · <?= e($place['landlord']) ?></span>
                            <?php if ($place['state'] === 'upcoming'): ?>
                                <span class="badge badge-info">Starts <?= e(format_date($place['start_date'])) ?></span>
                            <?php else: ?>
                                <span class="ws-tn-home-when">Since <?= e(format_date($place['start_date'])) ?></span>
                                <?= status_badge('tenancy', $place['status']) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="card span-12" aria-labelledby="tn-all">
        <div class="section-head ws-doc-head">
            <div>
                <h2 id="tn-all">Every tenancy recorded for you</h2>
                <p class="muted">Newest first, including invitations you declined.</p>
            </div>
            <span class="ws-tn-count"><?= e(count($rows)) ?><span class="sr-only"> <?= count($rows) === 1 ? 'tenancy' : 'tenancies' ?></span></span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Property</th>
                    <th scope="col">Landlord</th>
                    <th scope="col">Period</th>
                    <th scope="col">Status</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td>
                            <a href="<?= e(url('/tenant/tenancies/' . $row['id'])) ?>"><?= e($name($row)) ?></a>
                            <span class="ws-tn-sub"><span class="ref"><?= e($row['reference']) ?></span> · <?= e($row['city']) ?></span>
                        </td>
                        <td><?= e($row['landlord_institution_name']) ?></td>
                        <?php // The stay as lived: a recorded move-out ends it (as on the rail above); the lease end stays as context. ?>
                        <?php $movedOut = ($row['moved_out_on'] ?? null) !== null ? substr((string) $row['moved_out_on'], 0, 10) : null; ?>
                        <td class="nowrap">
                            <?= e(format_date($row['start_date'])) ?> – <?= $movedOut !== null ? e(format_date($movedOut)) : ($row['end_date'] !== null ? e(format_date($row['end_date'])) : 'open-ended') ?>
                            <?php if ($movedOut !== null && $row['end_date'] !== null && $movedOut !== substr((string) $row['end_date'], 0, 10)): ?>
                                <span class="ws-tn-sub">Moved out · lease to <?= e(format_date($row['end_date'])) ?></span>
                            <?php endif; ?>
                        </td>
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
</div>
<?php endif; ?>
