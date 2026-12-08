<?php
/**
 * Edit a property (FR4).
 *
 * @var array<string, mixed> $property
 * @var string $address
 * @var bool $stand_locked
 * @var bool $occupancy_locked
 * @var string $retrieved_at
 * @var list<string> $propertyTypes
 * @var list<string> $occupancyTypes
 */
$values = [
    'stand_number' => (string) $property['stand_number'],
    'address' => $address,
    'city' => (string) $property['city'],
    'locality' => (string) ($property['locality'] ?? ''),
    'ward' => (string) ($property['ward'] ?? ''),
    'property_type' => (string) $property['property_type'],
    'occupancy_type' => (string) $property['occupancy_type'],
];
$standLocked = $stand_locked;
$occupancyLocked = $occupancy_locked;
$base = '/landlord/properties/' . $property['id'];
$endorsement = (string) $property['endorsement_status'];
$endorsementText = ['pending' => 'Awaiting endorsement', 'rejected' => 'Not endorsed'][$endorsement] ?? null;
?>
<div class="page-header">
    <div>
        <h1>Edit property</h1>
        <p class="muted mb-0"><?= e(\App\Services\Dashboards\LandlordPropertyName::display($property['stand_number'])) ?> · <?= e($property['city']) ?> · retrieved <?= e(format_date($retrieved_at, true)) ?>.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url($base)) ?>">Back to property</a>
    </div>
</div>

<?php if ($property['endorsement_status'] === 'rejected'): ?>
    <div class="alert alert-warning" role="status">
        <p><strong>This property was not endorsed.</strong>
            <?php if ($property['endorsement_note'] !== null): ?>Reviewer's note: <?= e($property['endorsement_note']) ?><?php endif; ?></p>
        <p>Correct the details below. Saving resubmits the property for endorsement.</p>
    </div>
<?php elseif ($property['endorsement_status'] === 'endorsed'): ?>
    <div class="alert alert-info" role="status">
        This property is endorsed. Changing the street address or city returns it to pending endorsement,
        and new certificates cannot be issued for it until it is endorsed again.
        <strong>Saving a new street address or city also immediately revokes every valid proof of residence
        certificate issued for this property</strong>, because those certificates certify the old address.
    </div>
<?php endif; ?>

<div class="dash">
    <section class="card span-8" aria-labelledby="ll-prop-edit">
        <h2 class="sr-only" id="ll-prop-edit">Property details</h2>
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url($base)) ?>" novalidate>
            <?= csrf_field() ?>
            <?= method_field('PUT') ?>
            <?php require __DIR__ . '/_fields.php'; ?>
            <p class="muted small">Fields marked <span class="req">*</span> are required.</p>
            <div class="actions">
                <button type="submit" class="btn btn-primary">
                    <?= $endorsement === 'rejected' ? 'Save and resubmit' : 'Save changes' ?>
                </button>
                <a class="btn btn-link" href="<?= e(url($base)) ?>">Cancel</a>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-ll-howto" aria-labelledby="ll-prop-saving">
        <p class="ws-ll-howto-status"><?= status_badge('endorsement', $endorsement, $endorsementText) ?></p>
        <h2 id="ll-prop-saving">What saving does</h2>
        <ul class="ws-ll-howto-list">
            <?php if ($endorsement === 'endorsed'): ?>
                <li><?= icon('alert-triangle') ?><span>A new street address or city returns the property to pending endorsement and revokes its valid certificates.</span></li>
                <li><?= icon('lock') ?><span>The stand number is locked: the endorsement vouches for it.</span></li>
                <li><?= icon('check') ?><span>A new property type or suburb is saved as it is.</span></li>
            <?php elseif ($endorsement === 'rejected'): ?>
                <li><?= icon('refresh') ?><span>Saving resubmits the property for endorsement with your corrections.</span></li>
                <li><?= icon('info') ?><span>No certificate can be issued until it is endorsed.</span></li>
            <?php else: ?>
                <li><?= icon('clock') ?><span>The property stays pending endorsement; your changes are what the reviewer sees.</span></li>
                <li><?= icon('info') ?><span>No certificate can be issued until it is endorsed.</span></li>
            <?php endif; ?>
            <li><?= icon('shield') ?><span>Every change is recorded in the audit trail.</span></li>
        </ul>
    </aside>
</div>
