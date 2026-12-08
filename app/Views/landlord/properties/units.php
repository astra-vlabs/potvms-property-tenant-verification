<?php
/**
 * Units of a multi-occupancy property (FR3, §5.3): every unit with its occupancy, status and open
 * tenancies, and the form to add one beside it. A unit with an open tenancy cannot be
 * deactivated (PropertyService refuses it too).
 *
 * @var array<string, mixed> $property
 * @var list<array<string, mixed>> $units
 * @var list<string> $unitOccupancyTypes
 * @var string $retrieved_at
 */

use App\Services\Dashboards\LandlordPropertyName;

$base = '/landlord/properties/' . $property['id'];
$isMulti = $property['occupancy_type'] === 'multi';
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$active = count(array_filter($units, static fn (array $u): bool => $u['status'] === 'active'));
$inUse = count(array_filter($units, static fn (array $u): bool => (int) $u['open_tenancies'] > 0));
?>
<div class="page-header">
    <div>
        <h1>Units</h1>
        <p class="muted mb-0">
            <?= e(LandlordPropertyName::display($property['stand_number'])) ?> · <?= e($property['city']) ?>
            · retrieved <?= e(format_date($retrieved_at, true)) ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url($base)) ?>">Back to property</a>
    </div>
</div>

<?php if (!$isMulti): ?>
    <div class="alert alert-info" role="status">
        This is a single-occupancy property: it is let as a whole, so it has no units.
        Units can be added only to multi-occupancy properties.
    </div>
<?php else: ?>
<div class="dash">
    <section class="card span-8" aria-labelledby="ll-units">
        <div class="section-head ws-doc-head">
            <div>
                <h2 id="ll-units">Units of this property</h2>
                <p class="kv-inline">
                    <span><strong><?= e($active) ?></strong> active</span>
                    <span><strong><?= e(count($units) - $active) ?></strong> inactive</span>
                    <span><strong><?= e($inUse) ?></strong> with an open tenancy</span>
                </p>
            </div>
            <span class="ws-ll-count"><?= e(count($units)) ?><span class="sr-only"> <?= count($units) === 1 ? 'unit' : 'units' ?></span></span>
        </div>
        <?php if ($units === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>No units yet. Add the flats, rooms or cottages that are let separately.</p>
            </div>
        <?php else: ?>
            <ul class="ws-ll-unit-list" aria-label="Units">
                <?php foreach ($units as $unit): ?>
                    <?php $open = (int) $unit['open_tenancies']; ?>
                    <li class="ws-ll-unit<?= $unit['status'] !== 'active' ? ' is-inactive' : '' ?>">
                        <span class="ws-ll-unit-icon"><?= icon($unit['occupancy_type'] === 'shared' ? 'users' : 'home') ?></span>
                        <div class="ws-ll-unit-main">
                            <p class="ws-ll-unit-label"><?= e($unit['label']) ?> <?= status_badge('unit', (string) $unit['status']) ?></p>
                            <p class="ws-ll-unit-meta">
                                <?= e($unit['occupancy_type'] === 'shared' ? 'Shared (several tenancies)' : 'Single (one tenancy)') ?>
                                · <?= $open === 0 ? 'no open tenancy' : e($open . ' open ' . ($open === 1 ? 'tenancy' : 'tenancies')) ?>
                            </p>
                        </div>
                        <div class="ws-ll-unit-action">
                            <?php if ($unit['status'] === 'active'): ?>
                                <?php if ($open > 0): ?>
                                    <span class="muted small">In use — cannot be deactivated</span>
                                <?php else: ?>
                                    <form method="post" action="<?= e(url($base . '/units/' . $unit['id'] . '/deactivate')) ?>" class="inline"
                                          data-confirm="Deactivate unit <?= e($unit['label']) ?>? No new tenancies can be created for it.">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-small" aria-label="<?= e('Deactivate ' . $unit['label']) ?>">Deactivate</button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                <form method="post" action="<?= e(url($base . '/units/' . $unit['id'] . '/reactivate')) ?>" class="inline">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-small" aria-label="<?= e('Reactivate ' . $unit['label']) ?>">Reactivate</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card card-canvas span-4 ws-ll-howto" aria-labelledby="ll-unit-add">
        <h2 id="ll-unit-add">Add a unit</h2>
        <p class="muted">Each unit is one lettable space: a tenancy is recorded against it.</p>
        <form method="post" action="<?= e(url($base . '/units')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="<?= e($fieldClass('label')) ?>">
                <label for="label">Unit label <span class="req" aria-hidden="true">*</span></label>
                <input id="label" name="label" type="text" required maxlength="40" value="<?= e(old('label')) ?>" aria-describedby="label_hint">
                <span class="hint" id="label_hint">For example "Flat 5", "Room 2" or "Cottage". Must be unique within this property.</span>
                <?php if (error('label') !== null): ?><span class="error-text"><?= e(error('label')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('occupancy_type')) ?>">
                <label for="occupancy_type">Unit occupancy <span class="req" aria-hidden="true">*</span></label>
                <select id="occupancy_type" name="occupancy_type" required>
                    <?php foreach ($unitOccupancyTypes as $type): ?>
                        <option value="<?= e($type) ?>"<?= old('occupancy_type', 'single') === $type ? ' selected' : '' ?>>
                            <?= e($type === 'shared' ? 'Shared (e.g. a shared room; several tenancies)' : 'Single (one tenancy at a time)') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (error('occupancy_type') !== null): ?><span class="error-text"><?= e(error('occupancy_type')) ?></span><?php endif; ?>
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-primary"><?= icon('plus') ?>Add unit</button>
            </div>
        </form>
    </section>
</div>
<?php endif; ?>
