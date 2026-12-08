<?php
/**
 * Register a property (FR3): the form, and beside it what happens after registering.
 *
 * @var list<string> $propertyTypes
 * @var list<string> $occupancyTypes
 */
$values = ['stand_number' => '', 'address' => '', 'city' => 'Harare', 'locality' => '', 'ward' => '', 'property_type' => 'residential', 'occupancy_type' => 'single'];
$standLocked = false;
$occupancyLocked = false;
?>
<div class="page-header">
    <div>
        <h1>Register a property</h1>
        <p class="muted mb-0">The property will be managed by <?= e($user->institutionName) ?> and starts pending council endorsement.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/properties')) ?>">Back to properties</a>
    </div>
</div>

<div class="dash">
    <section class="card span-8" aria-labelledby="ll-prop-form">
        <h2 class="sr-only" id="ll-prop-form">Property details</h2>
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url('/landlord/properties')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php require __DIR__ . '/_fields.php'; ?>
            <p class="muted small">Fields marked <span class="req">*</span> are required.</p>
            <div class="actions">
                <button type="submit" class="btn btn-primary">Register property</button>
                <a class="btn btn-link" href="<?= e(url('/landlord/properties')) ?>">Cancel</a>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-ll-howto" aria-labelledby="ll-prop-howto">
        <div class="ws-ll-howto-art"><?= illustration('step-register-property') ?></div>
        <h2 id="ll-prop-howto">What happens next</h2>
        <ol class="timeline-rail ws-ll-howto-steps">
            <li class="is-current" aria-current="step"><span class="rail-label">You register the stand</span><span class="rail-date">Its address is stored encrypted</span></li>
            <li><span class="rail-label">The council endorses it</span><span class="rail-date">An administrator checks the stand against the council roll</span></li>
            <li><span class="rail-label">You record who lives there</span><span class="rail-date">Add units if it is let per unit, then invite each tenant</span></li>
        </ol>
    </aside>
</div>
