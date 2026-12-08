<?php
/**
 * New investigative access request (FR13). The docket, lawful purpose, authorisation basis
 * and subjects are never re-populated from old input (the kernel does not flash them); only
 * the scope and expiry survive a validation error.
 *
 * @var int $max_days
 * @var string $min_expiry
 * @var string $max_expiry
 * @var string $default_expiry
 * @var list<string> $scopes
 * @var int $subject_rows
 */
$scopeHints = [
    'identity_summary' => 'Full name, POTVMS reference and identity trust tier.',
    'current_residence' => 'Address, city and unit of the current active tenancy, and since when.',
    'tenancy_history' => 'Every confirmed tenancy: address, dates and status.',
];
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1>New investigative access request</h1>
        <p class="muted">A supervisor of your institution must approve the request before any data is shown. The submission itself is logged.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>
<?php if (errors() !== []): ?>
    <div class="alert alert-info" role="status">
        <p class="mb-0">For security, the docket reference, lawful purpose, authorisation basis and subjects are never kept after an error. Enter them again.</p>
    </div>
<?php endif; ?>

<div class="dash">
<form method="post" action="<?= e(url('/zrp/requests')) ?>" class="card span-8 ws-zrp-form" novalidate>
    <?= csrf_field() ?>

    <h2>Case</h2>
    <div class="<?= e($fieldClass('docket_reference')) ?>">
        <label for="docket_reference">Docket reference <span class="req" aria-hidden="true">*</span></label>
        <input id="docket_reference" name="docket_reference" type="text" required maxlength="60"
               autocomplete="off" placeholder="CR 123/09/2026">
        <span class="hint">Stored encrypted; the audit log keeps only a keyed hash of it.</span>
        <?php if (error('docket_reference') !== null): ?><span class="error-text"><?= e(error('docket_reference')) ?></span><?php endif; ?>
    </div>

    <div class="<?= e($fieldClass('lawful_purpose')) ?>">
        <label for="lawful_purpose">Lawful purpose <span class="req" aria-hidden="true">*</span></label>
        <textarea id="lawful_purpose" name="lawful_purpose" required maxlength="2000"
                  data-min-length="30" data-counter="lawful-purpose-counter"></textarea>
        <span class="counter" id="lawful-purpose-counter" aria-live="polite">At least 30 characters</span>
        <span class="hint">Explain why this information is needed for the investigation.</span>
        <?php if (error('lawful_purpose') !== null): ?><span class="error-text"><?= e(error('lawful_purpose')) ?></span><?php endif; ?>
    </div>

    <div class="<?= e($fieldClass('authorisation_basis')) ?>">
        <label for="authorisation_basis">Authorisation basis <span class="req" aria-hidden="true">*</span></label>
        <textarea id="authorisation_basis" name="authorisation_basis" required maxlength="1000"></textarea>
        <span class="hint">The legal provision or warrant that authorises the request.</span>
        <?php if (error('authorisation_basis') !== null): ?><span class="error-text"><?= e(error('authorisation_basis')) ?></span><?php endif; ?>
    </div>

    <fieldset class="<?= e($fieldClass('scope')) ?>">
        <legend>Scope <span class="req" aria-hidden="true">*</span></legend>
        <p class="hint mt-0">Request only what the investigation needs. The supervisor may narrow it.</p>
        <?php foreach ($scopes as $scope): ?>
            <label class="checkbox" for="scope_<?= e($scope) ?>">
                <input type="checkbox" id="scope_<?= e($scope) ?>" name="scope_<?= e($scope) ?>" value="1"<?= old('scope_' . $scope) ? ' checked' : '' ?>>
                <span><strong><?= e(label($scope)) ?></strong> <span class="muted small">— <?= e($scopeHints[$scope] ?? '') ?></span></span>
            </label>
        <?php endforeach; ?>
        <?php if (error('scope') !== null): ?><span class="error-text"><?= e(error('scope')) ?></span><?php endif; ?>
    </fieldset>

    <div class="<?= e($fieldClass('requested_expires_at')) ?>">
        <label for="requested_expires_at">Access needed until <span class="req" aria-hidden="true">*</span></label>
        <input id="requested_expires_at" name="requested_expires_at" type="datetime-local" required
               min="<?= e($min_expiry) ?>" max="<?= e($max_expiry) ?>" value="<?= e(old('requested_expires_at', $default_expiry)) ?>">
        <span class="hint">At most <?= e($max_days) ?> days from now. Access ends automatically at this time.</span>
        <?php if (error('requested_expires_at') !== null): ?><span class="error-text"><?= e(error('requested_expires_at')) ?></span><?php endif; ?>
    </div>

    <h2 class="mt-1">Subjects</h2>
    <p class="muted small">Identify each person by national ID (e.g. 63-123456 A 42) or passport number. The number itself is never stored: POTVMS keeps only a keyed hash of it, plus a link to the matching tenant profile if there is one. Add a name or description so you can recognise the subject later; it is stored encrypted.</p>
    <?php for ($n = 1; $n <= $subject_rows; $n++): ?>
        <fieldset>
            <legend>Subject <?= e($n) ?><?php if ($n === 1): ?> <span class="req" aria-hidden="true">*</span><?php else: ?> <span class="muted small">(optional)</span><?php endif; ?></legend>
            <div class="form-row">
                <div class="<?= e($fieldClass("subject_{$n}_type")) ?>">
                    <label for="subject_<?= e($n) ?>_type">Identified by</label>
                    <select id="subject_<?= e($n) ?>_type" name="subject_<?= e($n) ?>_type">
                        <option value="national_id" selected>National ID</option>
                        <option value="passport">Passport</option>
                    </select>
                </div>
                <div class="<?= e($fieldClass("subject_{$n}_identifier")) ?>">
                    <label for="subject_<?= e($n) ?>_identifier">ID or passport number<?php if ($n === 1): ?> <span class="req" aria-hidden="true">*</span><?php endif; ?></label>
                    <input id="subject_<?= e($n) ?>_identifier" name="subject_<?= e($n) ?>_identifier" type="text" maxlength="40"
                           autocomplete="off"<?= $n === 1 ? ' required' : '' ?>>
                    <?php if (error("subject_{$n}_identifier") !== null): ?><span class="error-text"><?= e(error("subject_{$n}_identifier")) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass("subject_{$n}_label")) ?>">
                    <label for="subject_<?= e($n) ?>_label">Name or description</label>
                    <input id="subject_<?= e($n) ?>_label" name="subject_<?= e($n) ?>_label" type="text" maxlength="120"
                           autocomplete="off" placeholder="e.g. Suspect, witness">
                </div>
            </div>
        </fieldset>
    <?php endfor; ?>
    <p class="muted small">More subjects can be added to an approved case; each needs supervisor approval.</p>

    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp')) ?>">Cancel</a>
        <button type="submit" class="btn btn-primary">Submit for supervisor review <?= icon('arrow-right') ?></button>
    </div>
</form>

<aside class="card card-canvas span-4 ws-zrp-aside" aria-labelledby="zrp-next-title">
    <div class="ws-zrp-aside-art"><?= illustration('role-police') ?></div>
    <h2 id="zrp-next-title">What happens next</h2>
    <ol class="timeline-rail ws-zrp-steps">
        <li class="is-current" aria-current="step"><span class="rail-label">You submit</span><span class="rail-date">The submission is logged</span></li>
        <li><span class="rail-label">A supervisor decides</span><span class="rail-date">Approve, narrow or deny, with a reason</span></li>
        <li><span class="rail-label">Access window</span><span class="rail-date">Approved scope, approved subjects, up to <?= e($max_days) ?> days</span></li>
        <li><span class="rail-label">Tenants are told</span><span class="rail-date">Each tenant whose record was viewed, after access ends</span></li>
    </ol>
    <p class="small muted mb-0">Every view of a subject's record is recorded in the audit log, and nothing is shown before a supervisor approves.</p>
</aside>
</div>
