<?php
/**
 * Tenancy history report (landlord, §5.12): a picker, one tenancy, or every tenancy on a property.
 * Tenancies created by the viewer's own institution only (ReportService + ReportGuard).
 *
 * @var string $mode picker | tenancy | property
 * @var array{reference: string, generated_at: string} $meta
 * @var list<string> $properties         (picker)
 * @var array<string, mixed> $tenancy    (tenancy)
 * @var list<array<string, mixed>> $history (tenancy)
 * @var list<array{label: string, date: string|null, state: string}> $rail (tenancy)
 * @var array{stand_number: string, address: string, city: string} $property (property)
 * @var list<array<string, mixed>> $tenancies (property)
 * @var list<list<array{label: string, date: string|null, state: string}>> $rails (property, one per tenancy)
 */

// One milestone rail (.timeline-rail): done, current (aria-current) and upcoming steps.
$renderRail = static function (array $items, string $label): void {
    if ($items === []) {
        return;
    }
    echo '<ol class="timeline-rail ws-rpt-rail" aria-label="' . e($label) . '">';
    foreach ($items as $item) {
        $class = match ($item['state']) {
            'done' => ' class="is-done"',
            'current' => ' class="is-current" aria-current="step"',
            default => '',
        };
        echo '<li' . $class . '><span class="rail-label">' . e($item['label']) . '</span>'
            . '<span class="rail-date">' . ($item['date'] !== null ? e(format_date($item['date'])) : '&nbsp;') . '</span></li>';
    }
    echo '</ol>';
};
$edge = static fn (string $status): string => match ($status) {
    'active' => ' is-valid',
    'disputed', 'terminated' => ' is-revoked',
    'awaiting_tenant_confirmation' => ' is-expired',
    default => '',
};
?>
<div class="page-header">
    <div>
        <h1>Tenancy history report</h1>
        <p class="muted">Tenancies created by your institution only.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/reports')) ?>">All reports</a>
        <?php if ($mode !== 'picker'): ?>
            <button type="button" class="btn" data-print>Print</button>
            <a class="btn" href="<?= e(url('/landlord/reports/tenancy-history')) ?>">Another report</a>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($mode === 'picker'): ?>
    <div class="dash ws-rpt">
        <section class="card span-6" aria-labelledby="rpt-one">
            <div class="section-head">
                <div>
                    <h2 id="rpt-one">One tenancy</h2>
                    <p class="muted">Its milestones and every status change, by reference.</p>
                </div>
            </div>
            <form method="get" action="<?= e(url('/landlord/reports/tenancy-history')) ?>" novalidate>
                <div class="field<?= error('tenancy') !== null ? ' has-error' : '' ?>">
                    <label for="tenancy">Tenancy reference <span class="req" aria-hidden="true">*</span></label>
                    <input id="tenancy" name="tenancy" type="text" maxlength="20" placeholder="TN-XXXX-XXXX" autocomplete="off" required>
                    <?php if (error('tenancy') !== null): ?><span class="error-text"><?= e(error('tenancy')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-primary">Show history</button>
            </form>
        </section>
        <section class="card span-6" aria-labelledby="rpt-property">
            <div class="section-head">
                <div>
                    <h2 id="rpt-property">Every tenancy on a property</h2>
                    <p class="muted">Who lived there and when, oldest first.</p>
                </div>
            </div>
            <?php if ($properties === []): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-documents') ?></div>
                    <p>Your institution does not manage any properties yet.</p>
                </div>
            <?php else: ?>
                <form method="get" action="<?= e(url('/landlord/reports/tenancy-history')) ?>" novalidate>
                    <div class="field">
                        <label for="property">Property <span class="req" aria-hidden="true">*</span></label>
                        <select id="property" name="property" required>
                            <?php foreach ($properties as $stand): ?>
                                <option value="<?= e($stand) ?>"><?= e($stand) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">Show history</button>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <p class="ws-rpt-meta">Reference <span class="ref"><?= e($meta['reference']) ?></span> · <?= e(format_date($meta['generated_at'], true)) ?></p>

<?php elseif ($mode === 'tenancy'): ?>
    <p class="ws-rpt-meta">
        Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>.
        To print, use your browser's print command.
    </p>

    <div class="ws-rpt">
        <section class="record-hero<?= e($edge((string) $tenancy['status'])) ?>" aria-labelledby="rpt-tenancy-ref">
            <div class="record-main">
                <p class="eyebrow eyebrow-plain">Tenancy managed by <?= e($tenancy['landlord']) ?></p>
                <div class="record-head">
                    <p class="record-ref" id="rpt-tenancy-ref"><?= e($tenancy['reference']) ?></p>
                    <?= status_badge('tenancy', (string) $tenancy['status'], null, 'badge-lg') ?>
                </div>
                <dl class="record-facts">
                    <div><dt>Property</dt><dd><span class="ref"><?= e($tenancy['stand_number']) ?></span><?= $tenancy['unit'] !== null ? ' · ' . e($tenancy['unit']) : '' ?></dd></div>
                    <div><dt>Address</dt><dd><?= e($tenancy['address']) ?>, <?= e($tenancy['city']) ?></dd></div>
                    <div><dt>Tenant</dt><dd>
                        <?php if ($tenancy['tenant_name'] !== null): ?>
                            <?= e($tenancy['tenant_name']) ?> <span class="muted">(<?= e($tenancy['tvms_reference']) ?>)</span>
                        <?php else: ?>
                            <span class="muted">Invited — not yet registered</span>
                        <?php endif; ?>
                    </dd></div>
                    <div><dt>Start date</dt><dd><?= e(format_date($tenancy['start_date'])) ?></dd></div>
                    <div><dt>End date</dt><dd><?= $tenancy['end_date'] !== null ? e(format_date($tenancy['end_date'])) : 'Open-ended' ?></dd></div>
                    <div><dt>Confirmed by tenant</dt><dd><?= e(format_date($tenancy['confirmed_at'], true)) ?></dd></div>
                    <?php if ($tenancy['ended_at'] !== null): ?>
                        <div><dt>Ended</dt><dd><?= e(format_date($tenancy['ended_at'], true)) ?><?= $tenancy['end_reason'] !== null ? ' — ' . e($tenancy['end_reason']) : '' ?></dd></div>
                    <?php endif; ?>
                    <?php if ($tenancy['moved_out_on'] !== null): ?>
                        <div><dt>Moved out</dt><dd><?= e(format_date($tenancy['moved_out_on'])) ?></dd></div>
                    <?php endif; ?>
                </dl>
            </div>
        </section>

        <?php if ($rail !== []): ?>
            <section class="card" aria-labelledby="rpt-milestones">
                <div class="section-head">
                    <div>
                        <h2 id="rpt-milestones">Milestones</h2>
                        <p class="muted">From the invitation to today; later dates are the agreed dates still to come.</p>
                    </div>
                </div>
                <?php $renderRail($rail, 'Milestones of tenancy ' . $tenancy['reference']); ?>
            </section>
        <?php endif; ?>

        <section class="card" aria-labelledby="rpt-history">
            <h2 id="rpt-history">Status history</h2>
            <?php if ($history === []): ?>
                <p class="empty">No status changes recorded.</p>
            <?php else: ?>
                <ol class="timeline">
                    <?php foreach ($history as $change): ?>
                        <li>
                            <strong><?= e(label((string) ($change['from_status'] ?? 'created'))) ?> → <?= e(label((string) $change['to_status'])) ?></strong>
                            <?php if ($change['reason'] !== null): ?><div><?= e($change['reason']) ?></div><?php endif; ?>
                            <div class="when">
                                <?= e(format_date((string) $change['created_at'], true)) ?>
                                · <?= $change['changed_by_name'] !== null ? e($change['changed_by_name']) : 'System' ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    </div>

<?php else: ?>
    <p class="ws-rpt-meta">
        Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>.
        To print, use your browser's print command.
    </p>

    <?php
    $living = count(array_filter($tenancies, static fn (array $t): bool => in_array($t['status'], ['active', 'disputed'], true)));
    $past = count(array_filter($tenancies, static fn (array $t): bool => in_array($t['status'], ['ended', 'terminated'], true)));
    ?>
    <div class="ws-rpt">
        <section class="record-hero" aria-labelledby="rpt-property-ref">
            <div class="record-main">
                <p class="eyebrow eyebrow-plain">Property</p>
                <div class="record-head ws-rpt-record-head">
                    <p class="record-ref" id="rpt-property-ref"><?= e($property['stand_number']) ?></p>
                    <p class="ws-rpt-record-sub"><?= e($property['address']) ?>, <?= e($property['city']) ?></p>
                </div>
                <dl class="record-facts">
                    <div><dt>Tenancies by your institution</dt><dd><?= e(count($tenancies)) ?></dd></div>
                    <div><dt>Living here now</dt><dd><?= e($living) ?></dd></div>
                    <div><dt>Moved out or terminated</dt><dd><?= e($past) ?></dd></div>
                </dl>
            </div>
        </section>

        <?php if ($tenancies === []): ?>
            <section class="card">
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                    <p>No tenancies have been created on this property by your institution.</p>
                </div>
            </section>
        <?php else: ?>
            <div class="section-head">
                <div>
                    <h2 id="rpt-lives">Who lived here, and when</h2>
                    <p class="muted">Each tenancy on this property, oldest first.</p>
                </div>
            </div>
            <ol class="ws-rpt-tenancies" aria-labelledby="rpt-lives">
                <?php foreach ($tenancies as $i => $t): ?>
                    <li class="card">
                        <div class="ws-rpt-tenancy-head">
                            <a class="ref" href="<?= e(url('/landlord/reports/tenancy-history', ['tenancy' => $t['reference']])) ?>"><?= e($t['reference']) ?></a>
                            <?= status_badge('tenancy', (string) $t['status']) ?>
                            <span class="ws-rpt-tenancy-who">
                                <?= $t['tenant_name'] !== null ? e($t['tenant_name']) : '<span class="muted">Invited — not yet registered</span>' ?><?= $t['unit'] !== null ? ' · ' . e($t['unit']) : '' ?>
                            </span>
                        </div>
                        <?php $renderRail($rails[$i] ?? [], 'Milestones of tenancy ' . $t['reference']); ?>
                    </li>
                <?php endforeach; ?>
            </ol>

            <div class="section-head section-head-lg ws-rpt-tables-head">
                <div>
                    <h2 id="rpt-tables">All tenancies</h2>
                    <p class="muted">The record behind the milestones.</p>
                </div>
            </div>
            <section class="card ws-rpt-record" aria-labelledby="rpt-tables">
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr><th scope="col">Tenancy</th><th scope="col">Unit</th><th scope="col">Tenant</th><th scope="col">From</th><th scope="col">To</th><th scope="col">Status</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($tenancies as $t): ?>
                            <tr>
                                <td><a class="ref" href="<?= e(url('/landlord/reports/tenancy-history', ['tenancy' => $t['reference']])) ?>"><?= e($t['reference']) ?></a></td>
                                <td><?= e($t['unit'] ?? '—') ?></td>
                                <td><?= $t['tenant_name'] !== null ? e($t['tenant_name']) : '<span class="muted">Invited — not yet registered</span>' ?></td>
                                <td class="nowrap"><?= e(format_date($t['start_date'])) ?></td>
                                <td class="nowrap"><?= $t['end_date'] !== null ? e(format_date($t['end_date'])) : 'Open-ended' ?></td>
                                <td><?= status_badge('tenancy', (string) $t['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </div>
<?php endif; ?>
