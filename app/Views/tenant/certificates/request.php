<?php
/**
 * Tenant: one certificate request.
 *
 * @var array<string, mixed> $request
 * @var array<string, mixed>|null $certificate
 */

use App\Services\Dashboards\LandlordPropertyName;

$status = (string) $request['status'];
?>
<div class="page-header">
    <div>
        <h1>Certificate request <span class="ref"><?= e($request['reference']) ?></span></h1>
        <p class="muted">Submitted <?= e(format_date($request['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/certificates')) ?>">Back to certificates</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($status === 'more_info_requested'): ?>
    <div class="alert alert-warning" role="status">
        <p><strong>The reviewer needs more information.</strong></p>
        <p><?= nl2br(e($request['decision_reason'])) ?></p>
    </div>
    <form method="post" action="<?= e(url('/tenant/certificates/requests/' . $request['id'] . '/respond')) ?>" class="card" novalidate>
        <?= csrf_field() ?>
        <h2>Your answer</h2>
        <div class="field<?= error('response') !== null ? ' has-error' : '' ?>">
            <label for="response">Answer <span class="req" aria-hidden="true">*</span></label>
            <textarea id="response" name="response" required maxlength="400" data-counter="response-counter"><?= e(old('response')) ?></textarea>
            <span class="counter" id="response-counter"></span>
            <span class="hint">If a document is needed, upload it under Documents first, then answer here.</span>
            <?php if (error('response') !== null): ?>
                <span class="error-text"><?= e(error('response')) ?></span>
            <?php endif; ?>
        </div>
        <div class="actions">
            <button type="submit" class="btn btn-primary">Send answer for review</button>
        </div>
    </form>
<?php elseif ($status === 'rejected'): ?>
    <div class="alert alert-error" role="status">
        <p><strong>This request was rejected.</strong></p>
        <p><?= nl2br(e($request['decision_reason'])) ?></p>
        <p>You can submit a new request once the problem has been fixed.</p>
    </div>
<?php elseif ($status === 'approved' && $certificate !== null): ?>
    <div class="alert alert-success" role="status">
        <p>Approved on <?= e(format_date($request['decided_at'], true)) ?>. Certificate
            <a class="ref" href="<?= e(url('/tenant/certificates/' . $certificate['id'])) ?>"><?= e($certificate['reference']) ?></a> has been issued.</p>
    </div>
<?php else: ?>
    <div class="alert alert-info" role="status">
        <p>Your request is waiting for the platform administrator. You do not need to do anything.</p>
    </div>
<?php endif; ?>

<section class="card">
    <h2>Details</h2>
    <dl class="dl">
        <dt>Request reference</dt>
        <dd class="ref"><?= e($request['reference']) ?></dd>
        <dt>Status</dt>
        <dd><?= status_badge('request', $status) ?></dd>
        <dt>Tenancy</dt>
        <dd class="ref"><?= e($request['tenancy_reference']) ?></dd>
        <dt>Property</dt>
        <dd><?= e(LandlordPropertyName::withUnit($request['stand_number'], $request['unit_label'])) ?>, <?= e($request['city']) ?></dd>
        <dt>Address on the certificate</dt>
        <dd><?= (int) $request['disclose_address'] === 1 ? 'Printed' : 'Withheld (city only)' ?></dd>
        <dt>Your note</dt>
        <dd><?= $request['tenant_note'] !== null ? nl2br(e($request['tenant_note'])) : '<span class="muted">—</span>' ?></dd>
        <dt>Submitted</dt>
        <dd><?= e(format_date($request['created_at'], true)) ?></dd>
        <dt>Last updated</dt>
        <dd><?= e(format_date($request['updated_at'], true)) ?></dd>
    </dl>
</section>
