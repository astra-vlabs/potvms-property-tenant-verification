<?php
/**
 * Edit a draft tenancy's unit and dates (property and tenant are fixed once created): the draft
 * as a record, the form, and beside it what happens when the draft is sent.
 *
 * @var array<string, mixed> $tenancy
 * @var list<array<string, mixed>> $units  active units of this tenancy's property
 */

use App\Services\Dashboards\LandlordPropertyName;

$selectedUnit = (string) old('unit_id', (string) ($tenancy['unit_id'] ?? ''));
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$isMulti = $tenancy['property_occupancy'] === 'multi';
?>
<div class="page-header">
    <div>
        <h1>Edit draft tenancy</h1>
        <p class="muted mb-0">Drafts are not visible to the tenant until you send the invitation.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies/' . $tenancy['id'])) ?>">Back to tenancy</a>
    </div>
</div>

<div class="dash">
    <section class="record-hero span-12" aria-labelledby="ll-draft-title">
        <div class="record-main">
            <h2 class="eyebrow" id="ll-draft-title">Draft tenancy</h2>
            <div class="record-head">
                <p class="record-ref"><?= e($tenancy['reference']) ?></p>
                <?= status_badge('tenancy', 'draft', null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div>
                    <dt>Property</dt>
                    <dd><?= e(LandlordPropertyName::display($tenancy['stand_number'])) ?><span class="ws-ll-sub"><?= e($tenancy['address']) ?>, <?= e($tenancy['city']) ?></span></dd>
                </div>
                <div>
                    <dt>Tenant</dt>
                    <dd>
                        <?php if ($tenancy['invited_unregistered']): ?>
                            Invited by national ID<span class="ws-ll-sub">Not yet registered</span>
                        <?php else: ?>
                            <?= e($tenancy['tenant_name']) ?><span class="ws-ll-sub ref"><?= e($tenancy['tvms_reference']) ?></span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div><dt>Fixed once created</dt><dd>Property and tenant<span class="ws-ll-sub">To change them, create a new tenancy</span></dd></div>
            </dl>
        </div>
    </section>

    <section class="card span-8" aria-labelledby="ll-draft-form">
        <h2 id="ll-draft-form"><?= $isMulti ? 'Unit and dates' : 'Dates' ?></h2>
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url('/landlord/tenancies/' . $tenancy['id'])) ?>" novalidate>
            <?= csrf_field() ?>
            <?= method_field('PUT') ?>
            <?php if ($isMulti): ?>
                <div class="<?= e($fieldClass('unit_id')) ?>">
                    <label for="unit_id">Unit <span class="req" aria-hidden="true">*</span></label>
                    <select id="unit_id" name="unit_id" required>
                        <option value="">Choose a unit</option>
                        <?php foreach ($units as $unit): ?>
                            <option value="<?= e($unit['id']) ?>"<?= $selectedUnit === $unit['id'] ? ' selected' : '' ?>>
                                <?= e($unit['label']) ?><?= $unit['occupancy_type'] === 'shared' ? ' (shared)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (error('unit_id') !== null): ?><span class="error-text"><?= e(error('unit_id')) ?></span><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="form-row">
                <div class="<?= e($fieldClass('start_date')) ?>">
                    <label for="start_date">Start date <span class="req" aria-hidden="true">*</span></label>
                    <input id="start_date" name="start_date" type="date" required value="<?= e(old('start_date', $tenancy['start_date'])) ?>">
                    <?php if (error('start_date') !== null): ?><span class="error-text"><?= e(error('start_date')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('end_date')) ?>">
                    <label for="end_date">End date</label>
                    <input id="end_date" name="end_date" type="date" value="<?= e(old('end_date', $tenancy['end_date'])) ?>" aria-describedby="end_date_hint">
                    <span class="hint" id="end_date_hint">Leave blank for an open-ended lease.</span>
                    <?php if (error('end_date') !== null): ?><span class="error-text"><?= e(error('end_date')) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-primary">Save draft</button>
                <a class="btn btn-link" href="<?= e(url('/landlord/tenancies/' . $tenancy['id'])) ?>">Cancel</a>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-ll-howto" aria-labelledby="ll-draft-next">
        <h2 id="ll-draft-next">When you send it</h2>
        <ol class="timeline-rail ws-ll-howto-steps">
            <li class="is-done"><span class="rail-label">Saved as a draft</span><span class="rail-date">Only your institution can see it</span></li>
            <li class="is-current" aria-current="step"><span class="rail-label">You send the invitation</span><span class="rail-date">From the tenancy page</span></li>
            <li><span class="rail-label">The tenant confirms</span><span class="rail-date">Then it counts as their residence from the start date</span></li>
        </ol>
    </aside>
</div>
