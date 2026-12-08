<?php
/**
 * One tenancy as its managing landlord sees it, with history and lifecycle actions (§5.5).
 *
 * @var array<string, mixed> $tenancy
 * @var list<array{from: ?string, to: string, reason: ?string, at: string, by: string}> $history
 * @var bool $rateable  confirmed, active/ended/terminated and not yet rated: the Ratings module accepts a rating (§5.10)
 * @var bool $rated     this institution has already rated the tenancy
 * @var string $retrievedAt
 * @var array<string, mixed> $household  the tenant's household panel (HouseholdPanelService::forLandlordTenancy)
 * @var array<string, mixed>|null $onChain  the chain panel (TenancyChainService::landlordPanel), null while the
 *      chain layer is off. With it on, a tenancy on chain is proposed, withdrawn and ended on chain (_chain.php);
 *      the MySQL withdraw, move-out and termination forms stay only while it is not on chain.
 */

use App\Services\Dashboards\LandlordPropertyName;

$status = (string) $tenancy['status'];
$base = '/landlord/tenancies/' . $tenancy['id'];
$today = date('Y-m-d');
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$fieldError = static fn (string $field): string => error($field) !== null ? '<span class="error-text">' . e(error($field)) . '</span>' : '';
$edge = ['active' => 'is-valid', 'awaiting_tenant_confirmation' => 'is-expired', 'disputed' => 'is-revoked'][$status] ?? '';
$startsLater = in_array($status, ['active', 'disputed'], true) && substr((string) $tenancy['start_date'], 0, 10) > substr($retrievedAt, 0, 10);
$onChain ??= null;
$chainMode = $onChain !== null;
$dbWithdraw = !$chainMode || $onChain['mysql']['withdraw'];
$dbEnd = !$chainMode || $onChain['mysql']['end'];
$hasActions = $status === 'draft' || ($status === 'awaiting_tenant_confirmation' && $dbWithdraw) || in_array($status, ['active', 'disputed'], true);

// Milestones of this tenancy, from its own record and status history.
$sentAt = null;
foreach ($history as $entry) {
    if ($entry['to'] === 'awaiting_tenant_confirmation') {
        $sentAt = $entry['at'];
        break;
    }
}
$milestones = [['Recorded', format_date($tenancy['created_at']), 'done']];
$milestones[] = $status === 'draft'
    ? ['Sent to the tenant', 'Not sent yet', 'current']
    : ['Sent to the tenant', $sentAt !== null ? format_date($sentAt) : 'Sent', 'done'];
$milestones[] = match (true) {
    $status === 'rejected' => ['Declined', $tenancy['rejected_at'] !== null ? format_date($tenancy['rejected_at']) : 'Declined', 'done'],
    $tenancy['confirmed_at'] !== null => ['Confirmed by the tenant', format_date($tenancy['confirmed_at']), 'done'],
    $status === 'awaiting_tenant_confirmation' => ['Confirmed by the tenant', 'Waiting for the tenant', 'current'],
    default => ['Confirmed by the tenant', 'After it is sent', 'todo'],
};
if (in_array($status, ['ended', 'terminated'], true)) {
    $milestones[] = [$status === 'terminated' ? 'Terminated' : 'Moved out', format_date($tenancy['moved_out_on'] ?? $tenancy['ended_at']), 'done'];
} elseif ($startsLater) {
    $milestones[] = ['Moves in', format_date($tenancy['start_date']), 'current'];
} elseif (in_array($status, ['active', 'disputed'], true)) {
    if ($status === 'disputed') {
        $disputedAt = null;
        foreach ($history as $entry) {
            $disputedAt = $entry['to'] === 'disputed' ? $entry['at'] : $disputedAt;
        }
        $milestones[] = ['Disputed', $disputedAt !== null ? format_date($disputedAt) : 'Open', 'current'];
    }
    $milestones[] = $tenancy['end_date'] !== null ? ['Lease ends', format_date($tenancy['end_date']), 'todo'] : ['Lease', 'Open-ended', 'todo'];
}
?>
<div class="page-header">
    <div>
        <h1>Tenancy</h1>
        <p class="muted mb-0">
            <?= e(LandlordPropertyName::withUnit($tenancy['stand_number'], $tenancy['unit_label'])) ?>, <?= e($tenancy['city']) ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies')) ?>">All tenancies</a>
        <?php if ($rateable): ?>
            <a class="btn" href="<?= e(url('/landlord/ratings/tenancies/' . $tenancy['id'])) ?>">Rate this tenant</a>
        <?php elseif ($rated): ?>
            <a class="btn" href="<?= e(url('/landlord/ratings')) ?>">Rated · view ratings</a>
        <?php endif; ?>
        <?php if ($status === 'draft'): ?>
            <a class="btn btn-primary" href="<?= e(url($base . '/edit')) ?>">Edit draft</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($chainMode): ?>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
<?php endif; ?>
<?php if ($status === 'draft'): ?>
    <div class="alert alert-info" role="status">This is a draft. The tenant cannot see it until you send the invitation.</div>
<?php elseif ($status === 'awaiting_tenant_confirmation'): ?>
    <div class="alert alert-info" role="status">
        Waiting for the tenant to confirm.
        <?php if ($tenancy['invited_unregistered']): ?>
            Nobody is registered with the national ID you entered yet; the invitation will be linked when that person registers.
        <?php elseif ($tenancy['trust_tier'] === 'pending'): ?>
            The tenant's identity has not been checked yet, so they can confirm only after an administrator checks it.
        <?php endif; ?>
    </div>
<?php elseif ($status === 'disputed'): ?>
    <div class="alert alert-warning" role="status">This tenancy is disputed. Resolve the dispute to return it to active, or record the move-out.</div>
<?php elseif ($status === 'rejected'): ?>
    <div class="alert alert-info" role="status">This invitation was declined<?= $tenancy['rejection_reason'] !== null ? ': ' . e($tenancy['rejection_reason']) : '' ?>.</div>
<?php endif; ?>

<div class="dash">
    <section class="record-hero <?= e($edge) ?> span-12" aria-labelledby="ll-tenancy-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain"><?= $tenancy['unit_label'] !== null ? 'Tenancy of a unit' : 'Tenancy of the whole property' ?></p>
            <div class="record-head">
                <p class="record-ref" id="ll-tenancy-ref"><?= e($tenancy['reference']) ?></p>
                <?= status_badge('tenancy', $status, null, 'badge-lg') ?>
                <?php if ($startsLater): ?><span class="badge badge-info badge-lg">Starts <?= e(format_date($tenancy['start_date'])) ?></span><?php endif; ?>
            </div>
            <dl class="record-facts">
                <div>
                    <dt>Property</dt>
                    <dd><?= e(LandlordPropertyName::display($tenancy['stand_number'])) ?><span class="ws-ll-sub"><?= e($tenancy['address']) ?>, <?= e($tenancy['city']) ?></span></dd>
                </div>
                <div>
                    <dt>Unit</dt>
                    <dd><?= $tenancy['unit_label'] !== null ? e($tenancy['unit_label']) . ($tenancy['unit_occupancy'] === 'shared' ? ' (shared)' : '') : 'Whole property' ?></dd>
                </div>
                <div>
                    <dt>Tenant</dt>
                    <dd>
                        <?php if ($tenancy['invited_unregistered']): ?>
                            <span class="muted">Invited by national ID (not yet registered)</span>
                        <?php else: ?>
                            <?= e($tenancy['tenant_name']) ?><br>
                            <span class="ref"><?= e($tenancy['tvms_reference']) ?></span>
                            <?= status_badge('trust', (string) $tenancy['trust_tier']) ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div><dt>Start date</dt><dd><?= e(format_date($tenancy['start_date'])) ?></dd></div>
                <div><dt>End date</dt><dd><?= $tenancy['end_date'] !== null ? e(format_date($tenancy['end_date'])) : 'Open-ended' ?></dd></div>
                <?php if ($tenancy['confirmed_at'] !== null): ?>
                    <div><dt>Confirmed by tenant</dt><dd><?= e(format_date($tenancy['confirmed_at'], true)) ?></dd></div>
                <?php endif; ?>
                <?php if ($tenancy['rejected_at'] !== null): ?>
                    <div><dt>Declined</dt><dd><?= e(format_date($tenancy['rejected_at'], true)) ?></dd></div>
                <?php endif; ?>
                <?php if ($tenancy['ended_at'] !== null): ?>
                    <div>
                        <dt><?= $status === 'terminated' ? 'Terminated' : 'Ended' ?></dt>
                        <dd><?= e(format_date($tenancy['ended_at'], true)) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($tenancy['moved_out_on'] !== null): ?>
                    <div><dt>Moved out on</dt><dd><?= e(format_date($tenancy['moved_out_on'])) ?></dd></div>
                <?php endif; ?>
                <div><dt>Created</dt><dd><?= e(format_date($tenancy['created_at'], true)) ?></dd></div>
                <?php if ($tenancy['ended_at'] !== null && $tenancy['end_reason'] !== null): ?>
                    <div class="record-fact-prose"><dt><?= $status === 'terminated' ? 'Why it was terminated' : 'Why it ended' ?></dt><dd><?= e($tenancy['end_reason']) ?></dd></div>
                <?php endif; ?>
            </dl>
            <ol class="timeline-rail ws-ll-milestones" aria-label="Milestones">
                <?php foreach ($milestones as [$text, $when, $state]): ?>
                    <li<?= $state === 'done' ? ' class="is-done"' : ($state === 'current' ? ' class="is-current" aria-current="step"' : '') ?>>
                        <span class="rail-label"><?= e($text) ?></span>
                        <span class="rail-date"><?= e($when) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <?php
    // The tenant's household, whatever its state (HouseholdPanelService::forLandlordTenancy): in full when it lives in a
    // tenancy this institution manages, else its reference, size and city only.
    $panel = $household;
    $panelId = 'll-tenancy-household';
    $panelClass = 'span-12';
    $panelEmbedded = false;
    $panelAction = null;
    require __DIR__ . '/../../partials/household-panel.php';
    ?>

    <?php if ($chainMode && $status !== 'draft'): ?>
        <?php require __DIR__ . '/_chain.php'; ?>
    <?php endif; ?>

    <section class="card <?= $hasActions ? 'span-5' : 'span-12' ?>" aria-labelledby="ll-tenancy-history">
        <div class="section-head">
            <div>
                <h2 id="ll-tenancy-history">Status history</h2>
                <p class="muted">Every change, oldest first.</p>
            </div>
        </div>
        <?php if ($history === []): ?>
            <p class="ws-tn-quiet">No history recorded.</p>
        <?php else: ?>
            <ol class="activity-feed mb-0">
                <?php foreach ($history as $entry): ?>
                    <?php
                    $icon = match ($entry['to']) {
                        'draft' => 'file-text',
                        'awaiting_tenant_confirmation' => 'mail',
                        'active' => $entry['from'] === 'active' ? 'refresh' : 'check',
                        'disputed' => 'alert-triangle',
                        'ended' => 'logout',
                        'terminated', 'rejected' => 'x-circle',
                        default => 'activity',
                    };
                    ?>
                    <li>
                        <span class="feed-icon"><?= icon($icon) ?></span>
                        <p class="feed-text">
                            <strong><?= $entry['from'] !== null && $entry['from'] !== $entry['to'] ? e(label($entry['from'])) . ' → ' : '' ?><?= e(label($entry['to'])) ?></strong>
                            <?php if ($entry['reason'] !== null): ?><span class="ws-ll-feed-where"><?= e($entry['reason']) ?></span><?php endif; ?>
                            <span class="ws-ll-feed-where"><?= e($entry['by']) ?></span>
                        </p>
                        <time class="feed-time" datetime="<?= e(date('c', strtotime($entry['at']))) ?>"><?= e(format_date($entry['at'], true)) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

<?php if ($hasActions): ?>
    <section class="card span-7" aria-labelledby="ll-tenancy-actions">
        <h2 id="ll-tenancy-actions">Actions</h2>
        <?php if (!$chainMode): ?>
            <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <?php endif; ?>

        <?php if ($status === 'draft'): ?>
            <form method="post" action="<?= e(url($base . '/send')) ?>" data-confirm="Send this invitation to the tenant?">
                <?= csrf_field() ?>
                <p>Check the details, then send the invitation. The tenant confirms or declines it from their workspace.</p>
                <button type="submit" class="btn btn-primary">Send invitation</button>
            </form>
        <?php endif; ?>

        <?php if ($status === 'awaiting_tenant_confirmation' && $dbWithdraw): ?>
            <form method="post" action="<?= e(url($base . '/withdraw')) ?>" data-confirm="Withdraw this invitation? This cannot be undone.">
                <?= csrf_field() ?>
                <h3>Withdraw the invitation</h3>
                <div class="<?= e($fieldClass('withdraw_reason')) ?>">
                    <label for="withdraw_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="withdraw_reason" name="withdraw_reason" type="text" required minlength="5" maxlength="200" value="<?= e(old('withdraw_reason')) ?>">
                    <?= $fieldError('withdraw_reason') ?>
                </div>
                <button type="submit" class="btn btn-danger">Withdraw invitation</button>
            </form>
        <?php endif; ?>

        <?php if ($status === 'active'): ?>
            <div class="grid grid-2">
                <form method="post" action="<?= e(url($base . '/renew')) ?>">
                    <?= csrf_field() ?>
                    <h3>Renew / extend</h3>
                    <?php if ($tenancy['end_date'] === null): ?>
                        <p class="muted">This lease is open-ended, so there is no end date to extend.</p>
                    <?php else: ?>
                        <div class="<?= e($fieldClass('renew_end_date')) ?>">
                            <label for="renew_end_date">New end date</label>
                            <input id="renew_end_date" name="renew_end_date" type="date" min="<?= e($tenancy['end_date']) ?>" value="<?= e(old('renew_end_date')) ?>">
                            <span class="hint">Not before the current end date (<?= e(format_date($tenancy['end_date'])) ?>). Leave blank to make the lease open-ended.</span>
                            <?= $fieldError('renew_end_date') ?>
                        </div>
                        <div class="<?= e($fieldClass('renew_note')) ?>">
                            <label for="renew_note">Note</label>
                            <input id="renew_note" name="renew_note" type="text" maxlength="150" value="<?= e(old('renew_note')) ?>">
                            <?= $fieldError('renew_note') ?>
                        </div>
                        <button type="submit" class="btn btn-primary">Renew tenancy</button>
                    <?php endif; ?>
                </form>

                <form method="post" action="<?= e(url($base . '/dispute')) ?>" data-confirm="Mark this tenancy as disputed?">
                    <?= csrf_field() ?>
                    <h3>Mark as disputed</h3>
                    <div class="<?= e($fieldClass('dispute_reason')) ?>">
                        <label for="dispute_reason">Reason for the dispute <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="dispute_reason" name="dispute_reason" required minlength="5" maxlength="200"><?= e(old('dispute_reason')) ?></textarea>
                        <?= $fieldError('dispute_reason') ?>
                    </div>
                    <button type="submit" class="btn">Mark as disputed</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if (($status === 'active' || $status === 'disputed') && !$dbEnd): ?>
            <?php if ($status === 'disputed'): ?>
                <form method="post" action="<?= e(url($base . '/resolve')) ?>" class="mt-1" data-confirm="Resolve this dispute? The tenancy continues.">
                    <?= csrf_field() ?>
                    <h3>Resolve the dispute</h3>
                    <input type="hidden" name="resolve_outcome" value="active">
                    <p class="muted">The tenancy continues. To end it, end it on chain above with the reason “Dispute ended the tenancy”.</p>
                    <div class="<?= e($fieldClass('resolve_reason')) ?>">
                        <label for="resolve_reason">Resolution <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="resolve_reason" name="resolve_reason" required minlength="5" maxlength="200"><?= e(old('resolve_reason')) ?></textarea>
                        <?= $fieldError('resolve_reason') ?>
                    </div>
                    <button type="submit" class="btn btn-primary">Resolve dispute</button>
                </form>
            <?php else: ?>
                <p class="muted small mt-1 mb-0">This tenancy is active on chain, so its move-out or early termination is recorded on chain above.</p>
            <?php endif; ?>
        <?php elseif ($status === 'active' || $status === 'disputed'): ?>
            <div class="grid grid-2 mt-1">
                <form method="post" action="<?= e(url($base . '/end')) ?>" data-confirm="Record the move-out? The tenancy ends and every certificate based on it is revoked.">
                    <?= csrf_field() ?>
                    <h3>Record move-out</h3>
                    <div class="<?= e($fieldClass('moved_out_on')) ?>">
                        <label for="moved_out_on">Move-out date <span class="req" aria-hidden="true">*</span></label>
                        <input id="moved_out_on" name="moved_out_on" type="date" required max="<?= e($today) ?>" value="<?= e(old('moved_out_on', $today)) ?>">
                        <?= $fieldError('moved_out_on') ?>
                    </div>
                    <div class="<?= e($fieldClass('end_note')) ?>">
                        <label for="end_note">Note</label>
                        <input id="end_note" name="end_note" type="text" maxlength="200" value="<?= e(old('end_note')) ?>">
                        <?= $fieldError('end_note') ?>
                    </div>
                    <button type="submit" class="btn btn-primary">Record move-out</button>
                </form>

                <?php if ($status === 'active'): ?>
                    <form method="post" action="<?= e(url($base . '/terminate')) ?>" data-confirm="Terminate this tenancy early? Every certificate based on it is revoked.">
                        <?= csrf_field() ?>
                        <h3>Terminate early</h3>
                        <div class="<?= e($fieldClass('terminate_reason')) ?>">
                            <label for="terminate_reason">Reason for termination <span class="req" aria-hidden="true">*</span></label>
                            <textarea id="terminate_reason" name="terminate_reason" required minlength="5" maxlength="200"><?= e(old('terminate_reason')) ?></textarea>
                            <?= $fieldError('terminate_reason') ?>
                        </div>
                        <div class="<?= e($fieldClass('terminate_moved_out_on')) ?>">
                            <label for="terminate_moved_out_on">Move-out date</label>
                            <input id="terminate_moved_out_on" name="terminate_moved_out_on" type="date" max="<?= e($today) ?>" value="<?= e(old('terminate_moved_out_on')) ?>">
                            <?= $fieldError('terminate_moved_out_on') ?>
                        </div>
                        <button type="submit" class="btn btn-danger">Terminate tenancy</button>
                    </form>
                <?php else: ?>
                    <form method="post" action="<?= e(url($base . '/resolve')) ?>" data-confirm="Resolve this dispute?">
                        <?= csrf_field() ?>
                        <h3>Resolve the dispute</h3>
                        <div class="<?= e($fieldClass('resolve_outcome')) ?>">
                            <span class="label">Outcome <span class="req" aria-hidden="true">*</span></span>
                            <label class="checkbox"><input type="radio" name="resolve_outcome" value="active"<?= old('resolve_outcome', 'active') === 'active' ? ' checked' : '' ?>> Tenancy continues (back to active)</label>
                            <label class="checkbox"><input type="radio" name="resolve_outcome" value="ended"<?= old('resolve_outcome') === 'ended' ? ' checked' : '' ?>> Tenancy ends (certificates are revoked)</label>
                            <?= $fieldError('resolve_outcome') ?>
                        </div>
                        <div class="<?= e($fieldClass('resolve_reason')) ?>">
                            <label for="resolve_reason">Resolution <span class="req" aria-hidden="true">*</span></label>
                            <textarea id="resolve_reason" name="resolve_reason" required minlength="5" maxlength="200"><?= e(old('resolve_reason')) ?></textarea>
                            <?= $fieldError('resolve_reason') ?>
                        </div>
                        <div class="<?= e($fieldClass('resolve_moved_out_on')) ?>">
                            <label for="resolve_moved_out_on">Move-out date (if the tenancy ends)</label>
                            <input id="resolve_moved_out_on" name="resolve_moved_out_on" type="date" max="<?= e($today) ?>" value="<?= e(old('resolve_moved_out_on')) ?>">
                            <?= $fieldError('resolve_moved_out_on') ?>
                        </div>
                        <button type="submit" class="btn btn-primary">Resolve dispute</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

    <?php // The tenancy's and its property's chain of custody while the chain layer is on (chain/provenance/_timeline.php); a draft has none. ?>
    <?php if ($status !== 'draft'): ?>
        <?php $provenanceOptions = ['class' => 'span-12']; require __DIR__ . '/../../chain/provenance/_timeline.php'; ?>
    <?php endif; ?>
</div>

<p class="muted small">Record <span class="ref"><?= e($tenancy['reference']) ?></span> · last changed <?= e(format_date($tenancy['updated_at'], true)) ?> · retrieved <?= e(format_date($retrievedAt, true)) ?></p>
