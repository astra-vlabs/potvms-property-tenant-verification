<?php
/**
 * Supervisor review of one request, with the approve / deny forms (FR14).
 *
 * @var array<string, mixed> $request
 * @var list<array<string, mixed>> $subjects
 * @var list<array<string, mixed>> $notes
 * @var list<array<string, mixed>> $extensions
 * @var list<array<string, mixed>> $flags
 * @var list<array<string, mixed>> $trail
 * @var int|null $docket_matches
 * @var array<string, bool> $can
 * @var int $max_days
 * @var string $viewed_at
 * @var array<string, mixed>|null $chain ZrpChainService::panel() (null with the blockchain layer off)
 */
$afterError = old('decision') === 'approve';
$requestedExpiry = $request['requested_expires_input'];
$heroContext = 'review';
$chain ??= null;
// With the blockchain layer on and a decision already prepared, the forms fold away under the step to sign.
$chainPending = $chain !== null && ($chain['available'] ?? false) && $chain['step'] !== null;
// A request the chain holds is decided (approved or denied) on chain; one it does not hold can only be denied, here.
$chainHolds = $chain !== null && ($chain['available'] ?? false) && $chain['state'] !== 'not_on_chain';
?>
<div class="page-header">
    <div>
        <h1>Review request</h1>
        <p class="muted">Submitted by <?= e($request['officer_name']) ?> on <?= e(format_date($request['created_at'], true)) ?> · viewed <?= e(format_date($viewed_at, true)) ?> · this view is logged.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/review')) ?>">Back to queue</a>
    </div>
</div>

<?php if ($docket_matches !== null && $docket_matches > 0): ?>
    <div class="alert alert-info">This docket reference appears on <?= e($docket_matches) ?> other request(s) of your institution.</div>
<?php endif; ?>

<?php require __DIR__ . '/../partials/request_hero.php'; ?>

<?php if ($chain !== null): ?>
    <?php $chainErrorInline = !$can['decide']; require __DIR__ . '/../partials/chain_step.php'; ?>
<?php endif; ?>

<div class="dash">
    <div class="span-7"><?php require __DIR__ . '/../partials/request_summary.php'; ?></div>
    <div class="span-5"><?php require __DIR__ . '/../partials/subjects.php'; ?></div>
</div>

<?php if (!$can['decide']): ?>
    <div class="alert alert-info">This request has already been decided.</div>
<?php else: ?>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
    <div class="section-head section-head-lg">
        <div>
            <h2 id="decision-title"><?= $chainPending ? 'Change your decision' : 'Your decision' ?></h2>
            <?php if ($chain !== null): ?>
                <p class="muted">Approve only what the investigation needs. You sign the decision with your own wallet, and it takes effect only once the chain confirms it; the contract refuses a decision by the requesting officer's wallet. Your written reason stays in POTVMS.</p>
            <?php else: ?>
                <p class="muted">Approve only what the investigation needs. Either way, the decision is logged and shown to the officer on the request page.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($chainPending): ?>
    <details class="details-flush zrp-chain-redo">
        <summary>Prepare a different decision (it replaces the one awaiting your signature)</summary>
    <?php endif; ?>
    <div class="dash">
        <section class="card span-7" aria-labelledby="approve-title">
            <div class="section-head"><div><h3 id="approve-title">Approve</h3></div></div>
            <?php if ($chain !== null && !$chainHolds): ?>
                <p class="pub-note zrp-chain-note-block"><?= icon('nodes') ?><span>The officer has not recorded this request on chain yet, so it cannot be approved: a grant exists only once the chain holds the request. You can deny it now.</span></p>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/zrp/review/' . $request['id'])) ?>" data-confirm="Approve this access request?" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="decision" value="approve">
                <fieldset class="field<?= error('scope') !== null ? ' has-error' : '' ?>">
                    <legend>Approved scope <span class="req" aria-hidden="true">*</span></legend>
                    <p class="hint mt-0">Untick anything the investigation does not need. You cannot add scope the officer did not request.</p>
                    <?php foreach ($request['requested_scope'] as $scope): ?>
                        <?php $checked = $afterError ? (bool) old('approve_' . $scope) : true; ?>
                        <label class="checkbox" for="approve_<?= e($scope) ?>">
                            <input type="checkbox" id="approve_<?= e($scope) ?>" name="approve_<?= e($scope) ?>" value="1"<?= $checked ? ' checked' : '' ?>>
                            <span><?= e(label($scope)) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php if (error('scope') !== null): ?><span class="error-text"><?= e(error('scope')) ?></span><?php endif; ?>
                </fieldset>
                <div class="field<?= error('expires_at') !== null ? ' has-error' : '' ?>">
                    <label for="expires_at">Access ends <span class="req" aria-hidden="true">*</span></label>
                    <input id="expires_at" name="expires_at" type="datetime-local" required max="<?= e($requestedExpiry) ?>"
                           value="<?= e(old('expires_at', $requestedExpiry)) ?>">
                    <span class="hint">No later than the requested expiry, and at most <?= e($max_days) ?> days from now.</span>
                    <?php if (error('expires_at') !== null): ?><span class="error-text"><?= e(error('expires_at')) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="approve_reason">Note to the officer</label>
                    <textarea id="approve_reason" name="reason" maxlength="1000"><?= $afterError ? e(old('reason')) : '' ?></textarea>
                </div>
                <button type="submit" class="btn btn-primary"><?= $chain !== null ? 'Approve, then sign on chain' : 'Approve access' ?></button>
            </form>
        </section>

        <section class="card span-5" aria-labelledby="deny-title">
            <div class="section-head"><div><h3 id="deny-title">Deny</h3></div></div>
            <form method="post" action="<?= e(url('/zrp/review/' . $request['id'])) ?>" data-confirm="Deny this access request?" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="decision" value="deny">
                <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                    <label for="deny_reason">Reason for denial <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="deny_reason" name="reason" required maxlength="1000"><?= !$afterError ? e(old('reason')) : '' ?></textarea>
                    <span class="hint">At least 10 characters. The officer sees this reason.</span>
                    <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger"><?= $chainHolds ? 'Deny, then sign on chain' : 'Deny request' ?></button>
            </form>
        </section>
    </div>
    <?php if ($chainPending): ?>
    </details>
    <?php endif; ?>
<?php endif; ?>

<?php if ($chain !== null): ?>
    <?php require __DIR__ . '/../partials/chain_record.php'; ?>
<?php endif; ?>

<?php
$canNote = $can['note'];
$noteReturnTo = 'review';
require __DIR__ . '/../partials/activity.php';
require __DIR__ . '/../partials/trail.php';
?>
