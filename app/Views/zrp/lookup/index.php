<?php
/**
 * ZRP "Person lookup" (new-upgrade/LOOKUPS-PLAN.md): one person, one docket, one purpose. Submitting starts the
 * existing supervised investigative request, pre-filled with the full residence scope; nothing is shown until a
 * different supervisor approves it. The identifier, docket, lawful purpose and basis are never re-populated from old
 * input (Kernel::NEVER_FLASH).
 *
 * @var list<array{code: string, label: string, requires_text: bool}> $purposes
 * @var int $max_days
 * @var string $min_expiry
 * @var string $max_expiry
 * @var string $default_expiry
 * @var list<string> $scopes
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$type = (string) old('subject_type', 'national_id');
$typeLabels = ['national_id' => 'National ID', 'passport' => 'Passport', 'reference' => 'POTVMS reference'];
$scopeHints = [
    'identity_summary' => 'Name, POTVMS reference and identity trust tier; also names the household members.',
    'current_residence' => 'The address lived at today, and since when.',
    'tenancy_history' => 'Every confirmed tenancy (address, dates, landlord) and every household membership.',
];
$hadErrors = errors() !== [];
?>
<div class="page-header">
    <div>
        <h1>Person lookup</h1>
        <p class="muted mb-0">Find where a person has lived. The lookup opens a supervised request for one person; the residence timeline appears in the case once a different supervisor approves it.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>
<?php if ($hadErrors): ?>
    <div class="alert alert-info" role="status">
        <p class="mb-0">For security, the identifier, docket, lawful purpose and authorisation basis are never kept after an error. Enter them again.</p>
    </div>
<?php endif; ?>

<div class="dash">
    <form method="post" action="<?= e(url('/zrp/lookup')) ?>" class="card span-8 ws-zrp-form" novalidate>
        <?= csrf_field() ?>
        <div class="ws-lk-gate"><?= icon('police-badge') ?><p><strong>Gate: supervised investigative request.</strong> Nothing is shown now. The request is logged, a supervisor approves, narrows or denies it, access ends at the time you set, and the person is told after access ends.</p></div>

        <h2>Person</h2>
        <fieldset class="<?= e($fieldClass('subject_type')) ?>">
            <legend>Identified by <span class="req" aria-hidden="true">*</span></legend>
            <div class="ws-lk-choice">
                <?php foreach ($typeLabels as $value => $text): ?>
                    <label><input type="radio" name="subject_type" value="<?= e($value) ?>"<?= $type === $value ? ' checked' : '' ?>> <?= e($text) ?></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="form-row">
            <div class="<?= e($fieldClass('subject_identifier')) ?>">
                <label for="subject_identifier">Number or reference <span class="req" aria-hidden="true">*</span></label>
                <input id="subject_identifier" name="subject_identifier" type="text" required maxlength="40" autocomplete="off" placeholder="63-123456 A 42 or TV-7K3Q-9XPA">
                <span class="hint">Never stored in clear: only a keyed hash, and the encrypted number for key rotation.</span>
                <?php if (error('subject_identifier') !== null): ?><span class="error-text"><?= e(error('subject_identifier')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('subject_label')) ?>">
                <label for="subject_label">Name or description</label>
                <input id="subject_label" name="subject_label" type="text" maxlength="120" autocomplete="off" placeholder="e.g. Suspect, witness">
            </div>
        </div>

        <h2 class="mt-1">Case and purpose</h2>
        <div class="form-row">
            <div class="<?= e($fieldClass('docket_reference')) ?>">
                <label for="docket_reference">Docket number <span class="req" aria-hidden="true">*</span></label>
                <input id="docket_reference" name="docket_reference" type="text" required maxlength="60" autocomplete="off" placeholder="CR 123/09/2026">
                <?php if (error('docket_reference') !== null): ?><span class="error-text"><?= e(error('docket_reference')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('purpose_code')) ?>">
                <label for="purpose_code">Purpose <span class="req" aria-hidden="true">*</span></label>
                <select id="purpose_code" name="purpose_code" required>
                    <?php foreach ($purposes as $purpose): ?>
                        <option value="<?= e($purpose['code']) ?>"<?= old('purpose_code') === $purpose['code'] ? ' selected' : '' ?>><?= e($purpose['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (error('purpose_code') !== null): ?><span class="error-text"><?= e(error('purpose_code')) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="<?= e($fieldClass('lawful_purpose')) ?>">
            <label for="lawful_purpose">Lawful purpose <span class="req" aria-hidden="true">*</span></label>
            <textarea id="lawful_purpose" name="lawful_purpose" required maxlength="2000" data-min-length="30" data-counter="lk-purpose-counter"></textarea>
            <span class="counter" id="lk-purpose-counter" aria-live="polite">At least 30 characters</span>
            <span class="hint">Stored encrypted with the request. The audit log keeps only the purpose code.</span>
            <?php if (error('lawful_purpose') !== null): ?><span class="error-text"><?= e(error('lawful_purpose')) ?></span><?php endif; ?>
        </div>
        <div class="<?= e($fieldClass('authorisation_basis')) ?>">
            <label for="authorisation_basis">Authorisation basis <span class="req" aria-hidden="true">*</span></label>
            <textarea id="authorisation_basis" name="authorisation_basis" required maxlength="1000"></textarea>
            <span class="hint">The legal provision or warrant that authorises the lookup.</span>
            <?php if (error('authorisation_basis') !== null): ?><span class="error-text"><?= e(error('authorisation_basis')) ?></span><?php endif; ?>
        </div>

        <fieldset class="<?= e($fieldClass('scope')) ?>">
            <legend>What the case may show <span class="req" aria-hidden="true">*</span></legend>
            <p class="hint mt-0">The full residence timeline is chosen for you. Untick what the investigation does not need; the supervisor may narrow it further.</p>
            <?php foreach ($scopes as $scope): ?>
                <?php $checked = $hadErrors ? (bool) old('scope_' . $scope) : true; ?>
                <label class="checkbox" for="lk_scope_<?= e($scope) ?>">
                    <input type="checkbox" id="lk_scope_<?= e($scope) ?>" name="scope_<?= e($scope) ?>" value="1"<?= $checked ? ' checked' : '' ?>>
                    <span><strong><?= e(label($scope)) ?></strong> <span class="muted small">— <?= e($scopeHints[$scope] ?? '') ?></span></span>
                </label>
            <?php endforeach; ?>
            <?php if (error('scope') !== null): ?><span class="error-text"><?= e(error('scope')) ?></span><?php endif; ?>
        </fieldset>

        <div class="form-row">
            <div class="<?= e($fieldClass('requested_expires_at')) ?>">
                <label for="requested_expires_at">Access needed until <span class="req" aria-hidden="true">*</span></label>
                <input id="requested_expires_at" name="requested_expires_at" type="datetime-local" required
                       min="<?= e($min_expiry) ?>" max="<?= e($max_expiry) ?>" value="<?= e(old('requested_expires_at', $default_expiry)) ?>">
                <span class="hint">At most <?= e($max_days) ?> days from now.</span>
                <?php if (error('requested_expires_at') !== null): ?><span class="error-text"><?= e(error('requested_expires_at')) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <span class="label">Priority</span>
                <label class="checkbox" for="urgent"><input type="checkbox" id="urgent" name="urgent" value="1"<?= old('urgent') ? ' checked' : '' ?>> <span>Urgent — raise the urgent flag for the supervisor</span></label>
            </div>
        </div>

        <div class="actions">
            <button type="submit" class="btn btn-primary"><?= icon('search') ?>Start the lookup</button>
            <a class="btn" href="<?= e(url('/zrp')) ?>">Cancel</a>
        </div>
    </form>

    <aside class="card card-canvas span-4 ws-lk-aside" aria-labelledby="lk-zrp-what">
        <div class="ws-zrp-aside-art"><?= illustration('role-police') ?></div>
        <h2 id="lk-zrp-what">What the case will show</h2>
        <ul class="list-check">
            <li>Every confirmed tenancy: address, dates and the landlord</li>
            <li>Where the person lives today, and since when</li>
            <li>Every household membership: the household, the relationship, joined and left</li>
            <li>The household's members and their dates, named only with the identity scope</li>
        </ul>
        <p class="ws-lk-never"><?= icon('shield') ?><span>Only after a different supervisor approves, only within the approved scope, only until access ends, and recorded once per person viewed.</span></p>
    </aside>
</div>
