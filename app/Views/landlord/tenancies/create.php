<?php
/**
 * Create a tenancy and (optionally) send the invitation (§5.5, §6.1 step 2).
 *
 * @var list<array<string, mixed>> $properties
 * @var list<array<string, mixed>> $units
 * @var string|null $preselect  property id from ?property= (only when the institution manages it)
 */

use App\Services\Dashboards\LandlordPropertyName;

$selectedProperty = (string) old('property_id', $preselect ?? '');
$selectedUnit = (string) old('unit_id', '');
$identifyBy = (string) old('identify_by', 'reference');
$unitsByProperty = [];
foreach ($units as $unit) {
    $unitsByProperty[$unit['stand_number']][] = $unit;
}
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1>New tenancy</h1>
        <p class="muted mb-0">
            Record who occupies one of your properties. The tenant must confirm the invitation before the
            tenancy becomes active and counts for proof of residence.
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies')) ?>">All tenancies</a>
    </div>
</div>

<?php if ($properties === []): ?>
    <div class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>Your institution does not manage any properties yet.
                <a href="<?= e(url('/landlord/properties/new')) ?>">Register a property</a> first.</p>
        </div>
    </div>
<?php else: ?>
<div class="dash">
    <section class="card span-8">
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url('/landlord/tenancies')) ?>" novalidate>
            <?= csrf_field() ?>

            <fieldset>
                <legend>Property</legend>
                <div class="form-row">
                    <div class="<?= e($fieldClass('property_id')) ?>">
                        <label for="property_id">Property <span class="req" aria-hidden="true">*</span></label>
                        <select id="property_id" name="property_id" required>
                            <option value="">Choose a property</option>
                            <?php foreach ($properties as $property): ?>
                                <option value="<?= e($property['id']) ?>"<?= $selectedProperty === $property['id'] ? ' selected' : '' ?>>
                                    <?= e(LandlordPropertyName::display($property['stand_number'])) ?> — <?= e($property['city']) ?> (<?= e($property['occupancy_type'] === 'multi' ? 'let per unit' : 'single occupancy') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (error('property_id') !== null): ?><span class="error-text"><?= e(error('property_id')) ?></span><?php endif; ?>
                    </div>
                    <div class="<?= e($fieldClass('unit_id')) ?>">
                        <label for="unit_id">Unit</label>
                        <select id="unit_id" name="unit_id">
                            <option value="">No unit (whole property)</option>
                            <?php foreach ($unitsByProperty as $stand => $propertyUnits): ?>
                                <optgroup label="<?= e(LandlordPropertyName::display((string) $stand)) ?>">
                                    <?php foreach ($propertyUnits as $unit): ?>
                                        <option value="<?= e($unit['id']) ?>"<?= $selectedUnit === $unit['id'] ? ' selected' : '' ?>>
                                            <?= e($unit['label']) ?><?= $unit['occupancy_type'] === 'shared' ? ' (shared)' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <span class="hint">Required for a property let per unit; leave as "No unit" for a single-occupancy property.</span>
                        <?php if (error('unit_id') !== null): ?><span class="error-text"><?= e(error('unit_id')) ?></span><?php endif; ?>
                    </div>
                </div>
            </fieldset>

            <fieldset>
                <legend>Tenant</legend>
                <div class="field">
                    <span class="label">Identify the tenant by <span class="req" aria-hidden="true">*</span></span>
                    <label class="checkbox">
                        <input type="radio" name="identify_by" value="reference"<?= $identifyBy === 'reference' ? ' checked' : '' ?>>
                        POTVMS reference (e.g. TV-7K3Q-9XPA)
                    </label>
                    <label class="checkbox">
                        <input type="radio" name="identify_by" value="national_id"<?= $identifyBy === 'national_id' ? ' checked' : '' ?>>
                        National ID (e.g. 63-123456 A 42) — works even if the tenant has not registered yet
                    </label>
                </div>
                <div class="<?= e($fieldClass('tenant_identifier')) ?>">
                    <label for="tenant_identifier">POTVMS reference or national ID <span class="req" aria-hidden="true">*</span></label>
                    <input id="tenant_identifier" name="tenant_identifier" type="text" required maxlength="40" autocomplete="off">
                    <span class="hint">
                        If nobody is registered with that national ID, the invitation waits and is linked when the tenant registers.
                        Finding a tenant by national ID counts towards your tenant-lookup limit. For privacy this field
                        is never kept after an error, so enter it again if the form comes back.
                    </span>
                    <?php if (error('tenant_identifier') !== null): ?><span class="error-text"><?= e(error('tenant_identifier')) ?></span><?php endif; ?>
                </div>
            </fieldset>

            <fieldset>
                <legend>Lease period</legend>
                <div class="form-row">
                    <div class="<?= e($fieldClass('start_date')) ?>">
                        <label for="start_date">Start date <span class="req" aria-hidden="true">*</span></label>
                        <input id="start_date" name="start_date" type="date" required value="<?= e(old('start_date')) ?>">
                        <?php if (error('start_date') !== null): ?><span class="error-text"><?= e(error('start_date')) ?></span><?php endif; ?>
                    </div>
                    <div class="<?= e($fieldClass('end_date')) ?>">
                        <label for="end_date">End date</label>
                        <input id="end_date" name="end_date" type="date" value="<?= e(old('end_date')) ?>">
                        <span class="hint">Leave blank for an open-ended lease. Must not be before the start date.</span>
                        <?php if (error('end_date') !== null): ?><span class="error-text"><?= e(error('end_date')) ?></span><?php endif; ?>
                    </div>
                </div>
            </fieldset>

            <div class="actions">
                <button type="submit" name="intent" value="send" class="btn btn-primary">Create and send invitation</button>
                <button type="submit" name="intent" value="draft" class="btn">Save as draft</button>
                <a class="btn btn-link" href="<?= e(url('/landlord/tenancies')) ?>">Cancel</a>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-ll-howto" aria-labelledby="ll-howto">
        <div class="ws-ll-howto-art"><?= illustration('step-invite-tenant') ?></div>
        <h2 id="ll-howto">What happens next</h2>
        <ol class="timeline-rail ws-ll-howto-steps">
            <li class="is-current" aria-current="step"><span class="rail-label">You record the tenancy</span><span class="rail-date">Send now, or save a draft the tenant cannot see</span></li>
            <li><span class="rail-label">The tenant confirms</span><span class="rail-date">From their own workspace, once their identity is checked</span></li>
            <li><span class="rail-label">It counts as residence</span><span class="rail-date">From the start date, on an endorsed property</span></li>
        </ol>
    </aside>
</div>
<?php endif; ?>
