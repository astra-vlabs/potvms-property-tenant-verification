<?php
/**
 * Tenant: request a Proof of Residence Certificate against an active tenancy.
 *
 * @var bool $has_profile
 * @var bool $identity_pending
 * @var list<array<string, mixed>> $tenancies
 */
$resubmitted = old('tenancy_id', null) !== null;
$disclose = $resubmitted ? old('disclose_address') === '1' : true;
?>
<div class="page-header">
    <div>
        <h1>Request a certificate</h1>
        <p class="muted">The platform administrator checks your tenancy, the property's council endorsement and your identity before issuing a certificate.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/certificates')) ?>">Back to certificates</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($identity_pending): ?>
    <div class="alert alert-warning" role="status">
        <p><strong>Your identity has not been checked yet.</strong></p>
        <p>A certificate can only be issued once an administrator has reviewed your national ID. Upload it under Documents first.</p>
    </div>
<?php endif; ?>

<?php if ($tenancies === []): ?>
    <p class="empty">
        You have no active tenancy. A certificate can only be requested once your landlord has recorded your tenancy
        and you have confirmed it under <a href="<?= e(url('/tenant/tenancies')) ?>">My tenancies</a>.
    </p>
<?php else: ?>
    <form method="post" action="<?= e(url('/tenant/certificates/requests')) ?>" class="card" novalidate>
        <?= csrf_field() ?>

        <div class="field<?= error('tenancy_id') !== null ? ' has-error' : '' ?>">
            <label for="tenancy_id">Tenancy <span class="req" aria-hidden="true">*</span></label>
            <select id="tenancy_id" name="tenancy_id" required>
                <option value="">Choose one of your active tenancies…</option>
                <?php foreach ($tenancies as $tenancy): ?>
                    <?php
                    $notStarted = (int) ($tenancy['not_started'] ?? 0) === 1;
                    $text = $tenancy['reference'] . ' — '
                        . \App\Services\Dashboards\LandlordPropertyName::withUnit((string) $tenancy['stand_number'], $tenancy['unit_label'])
                        . ', ' . $tenancy['city'] . ' (' . ($notStarted ? 'starts ' : 'since ') . format_date($tenancy['start_date']) . ')';
                    if ($notStarted) {
                        $text .= ' — not started yet';
                    }
                    if ($tenancy['endorsement_status'] !== 'endorsed') {
                        $text .= ' — property not yet endorsed';
                    }
                    if ((int) $tenancy['has_open_request'] === 1) {
                        $text .= ' — request already open';
                    }
                    ?>
                    <option value="<?= e($tenancy['id']) ?>"<?= old('tenancy_id') === $tenancy['id'] ? ' selected' : '' ?>><?= e($text) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (error('tenancy_id') !== null): ?>
                <span class="error-text"><?= e(error('tenancy_id')) ?></span>
            <?php endif; ?>
        </div>

        <div class="field">
            <label class="checkbox" for="disclose_address">
                <input type="checkbox" id="disclose_address" name="disclose_address" value="1"<?= $disclose ? ' checked' : '' ?>>
                <span>Print my address on the certificate</span>
            </label>
            <span class="hint">If you untick this, the certificate shows only the city and "Address withheld at holder's request". A bank you give a consent code to can still confirm that you live at the certified property.</span>
        </div>

        <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
            <label for="note">Note to the reviewer</label>
            <textarea id="note" name="note" maxlength="500" data-counter="note-counter"><?= e(old('note')) ?></textarea>
            <span class="counter" id="note-counter"></span>
            <?php if (error('note') !== null): ?>
                <span class="error-text"><?= e(error('note')) ?></span>
            <?php endif; ?>
        </div>

        <div class="actions">
            <button type="submit" class="btn btn-primary">Submit request</button>
            <a class="btn" href="<?= e(url('/tenant/certificates')) ?>">Cancel</a>
        </div>
    </form>
<?php endif; ?>
