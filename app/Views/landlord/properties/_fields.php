<?php
/**
 * Property form fields shared by the register and edit forms (included, not rendered alone).
 *
 * @var array{stand_number: string, address: string, city: string, locality: string, ward?: string, property_type: string, occupancy_type: string} $values
 * @var bool $standLocked
 * @var bool $occupancyLocked
 * @var list<string> $propertyTypes
 * @var list<string> $occupancyTypes
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="<?= e($fieldClass('stand_number')) ?>">
    <?php if ($standLocked): ?>
        <span class="label">Stand/cadastre number</span>
        <p class="ref mb-0"><?= e($values['stand_number']) ?></p>
        <span class="hint">Locked: this stand has been endorsed, and the endorsement vouches for this stand number.</span>
    <?php else: ?>
        <label for="stand_number">Stand/cadastre number <span class="req" aria-hidden="true">*</span></label>
        <input id="stand_number" name="stand_number" type="text" required maxlength="60" autocomplete="off"
               value="<?= e(old('stand_number', $values['stand_number'])) ?>" aria-describedby="stand_number_hint">
        <span class="hint" id="stand_number_hint">As on the council or deeds record, e.g. "Stand 4521 Avondale". Stored in capitals; must be unique across POTVMS.</span>
        <?php if (error('stand_number') !== null): ?><span class="error-text"><?= e(error('stand_number')) ?></span><?php endif; ?>
    <?php endif; ?>
</div>

<div class="<?= e($fieldClass('address')) ?>">
    <label for="address">Street address <span class="req" aria-hidden="true">*</span></label>
    <input id="address" name="address" type="text" required maxlength="255" autocomplete="off"
           value="<?= e(old('address', $values['address'])) ?>" aria-describedby="address_hint">
    <span class="hint" id="address_hint">Stored encrypted. Shown on proof of residence certificates for this property.</span>
    <?php if (error('address') !== null): ?><span class="error-text"><?= e(error('address')) ?></span><?php endif; ?>
</div>

<div class="form-row">
    <div class="<?= e($fieldClass('city')) ?>">
        <label for="city">City/town <span class="req" aria-hidden="true">*</span></label>
        <input id="city" name="city" type="text" required maxlength="80" value="<?= e(old('city', $values['city'])) ?>">
        <?php if (error('city') !== null): ?><span class="error-text"><?= e(error('city')) ?></span><?php endif; ?>
    </div>
    <div class="<?= e($fieldClass('locality')) ?>">
        <label for="locality">Suburb/locality</label>
        <input id="locality" name="locality" type="text" maxlength="120" value="<?= e(old('locality', $values['locality'])) ?>">
        <?php if (error('locality') !== null): ?><span class="error-text"><?= e(error('locality')) ?></span><?php endif; ?>
    </div>
</div>

<div class="<?= e($fieldClass('ward')) ?>">
    <label for="ward">Council ward <span class="muted small">(optional)</span></label>
    <input id="ward" name="ward" type="text" maxlength="40" inputmode="text" value="<?= e(old('ward', $values['ward'] ?? '')) ?>" aria-describedby="ward_hint">
    <span class="hint" id="ward_hint">A number such as 17, as on the council's ward map. Used only for area statistics, never on a certificate.</span>
    <?php if (error('ward') !== null): ?><span class="error-text"><?= e(error('ward')) ?></span><?php endif; ?>
</div>

<div class="form-row">
    <div class="<?= e($fieldClass('property_type')) ?>">
        <label for="property_type">Property type <span class="req" aria-hidden="true">*</span></label>
        <select id="property_type" name="property_type" required>
            <?php foreach ($propertyTypes as $type): ?>
                <option value="<?= e($type) ?>"<?= old('property_type', $values['property_type']) === $type ? ' selected' : '' ?>><?= e(label($type)) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (error('property_type') !== null): ?><span class="error-text"><?= e(error('property_type')) ?></span><?php endif; ?>
    </div>
    <div class="<?= e($fieldClass('occupancy_type')) ?>">
        <?php if ($occupancyLocked): ?>
            <span class="label">Occupancy</span>
            <p class="mb-0"><?= e($values['occupancy_type'] === 'multi' ? 'Multi-occupancy (units)' : 'Single occupancy') ?></p>
            <span class="hint">Locked: the property already has units or tenancies.</span>
        <?php else: ?>
            <label for="occupancy_type">Occupancy <span class="req" aria-hidden="true">*</span></label>
            <select id="occupancy_type" name="occupancy_type" required aria-describedby="occupancy_hint">
                <?php foreach ($occupancyTypes as $type): ?>
                    <option value="<?= e($type) ?>"<?= old('occupancy_type', $values['occupancy_type']) === $type ? ' selected' : '' ?>>
                        <?= e($type === 'multi' ? 'Multi-occupancy (flats, rooms, cottages)' : 'Single occupancy (one tenancy at a time)') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <span class="hint" id="occupancy_hint">Multi-occupancy properties are let per unit.</span>
            <?php if (error('occupancy_type') !== null): ?><span class="error-text"><?= e(error('occupancy_type')) ?></span><?php endif; ?>
        <?php endif; ?>
    </div>
</div>
