<?php
/**
 * One of the tenant's own tenancies: confirm/decline an invitation or record a move-out (§5.5, §6.1, §6.3).
 *
 * @var array<string, mixed> $tenancy
 * @var list<array{from: ?string, to: string, reason: ?string, at: string, by: string}> $history
 * @var bool $identityPending  identity unchecked: the invitation cannot be confirmed yet (§12.3)
 * @var string $retrievedAt
 * @var array<string, mixed> $household  your household panel (HouseholdPanelService::forTenant)
 * @var array<string, mixed>|null $onChain  the chain panel (TenancyChainService::tenantPanel), null while the
 *      chain layer is off. With it on, confirming happens on chain (_chain.php) and the MySQL decline and
 *      move-out forms stay only while the tenancy is not on chain.
 */

use App\Services\Dashboards\LandlordPropertyName;

$status = (string) $tenancy['status'];
$base = '/tenant/tenancies/' . $tenancy['id'];
$today = date('Y-m-d');
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$edge = ['active' => 'is-valid', 'awaiting_tenant_confirmation' => 'is-expired', 'disputed' => 'is-revoked'][$status] ?? '';
$startsLater = in_array($status, ['active', 'disputed'], true) && substr((string) $tenancy['start_date'], 0, 10) > substr($retrievedAt, 0, 10);
$onChain ??= null;
$chainMode = $onChain !== null;
$dbDecline = !$chainMode || $onChain['mysql']['reject'];
$dbMoveOut = !$chainMode || $onChain['mysql']['end'];
$hasActions = ($status === 'awaiting_tenant_confirmation' && $dbDecline) || ($status === 'active' && $dbMoveOut);

// Milestones of this tenancy as the tenant lives it.
$invitedAt = null;
foreach ($history as $entry) {
    if ($entry['to'] === 'awaiting_tenant_confirmation') {
        $invitedAt = $entry['at'];
        break;
    }
}
$milestones = [['Recorded by your landlord', $invitedAt !== null ? format_date($invitedAt) : format_date($tenancy['created_at']), 'done']];
$milestones[] = match (true) {
    $status === 'rejected' => ['You declined', $tenancy['rejected_at'] !== null ? format_date($tenancy['rejected_at']) : 'Declined', 'done'],
    $tenancy['confirmed_at'] !== null => ['You confirmed', format_date($tenancy['confirmed_at']), 'done'],
    default => ['You confirm', 'Waiting for you', 'current'],
};
if (in_array($status, ['ended', 'terminated'], true)) {
    $milestones[] = ['Moved in', format_date($tenancy['start_date']), 'done'];
    $milestones[] = ['Moved out', format_date($tenancy['moved_out_on'] ?? $tenancy['ended_at']), 'done'];
} elseif ($startsLater) {
    $milestones[] = ['Moving in', format_date($tenancy['start_date']), 'current'];
} elseif (in_array($status, ['active', 'disputed'], true)) {
    $milestones[] = ['Moved in', format_date($tenancy['start_date']), 'done'];
    $milestones[] = $tenancy['end_date'] !== null ? ['Lease ends', format_date($tenancy['end_date']), 'todo'] : ['Lease', 'Open-ended', 'todo'];
} elseif ($status === 'awaiting_tenant_confirmation') {
    $milestones[] = ['Moving in', format_date($tenancy['start_date']), 'todo'];
}
?>
<div class="page-header">
    <div>
        <h1>Tenancy</h1>
        <p class="muted mb-0"><?= e($tenancy['landlord_institution_name']) ?> · <?= e(LandlordPropertyName::withUnit($tenancy['stand_number'], $tenancy['unit_label'] ?? null)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/tenancies')) ?>">All my tenancies</a>
    </div>
</div>

<?php if ($chainMode): ?>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
<?php endif; ?>
<?php if ($status === 'awaiting_tenant_confirmation' && !$chainMode): ?>
    <div class="alert alert-info" role="status">
        <?= e($tenancy['landlord_institution_name']) ?> has recorded you as the tenant of this property.
        Confirm only if you live (or will live) there. Once confirmed, the tenancy counts for proof of residence.
    </div>
<?php elseif ($status === 'disputed'): ?>
    <div class="alert alert-warning" role="status">Your landlord has marked this tenancy as disputed. Contact them to resolve it.</div>
<?php endif; ?>

<div class="dash">
    <section class="record-hero <?= e($edge) ?> span-12" aria-labelledby="tn-tenancy-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain"><?= $tenancy['unit_label'] !== null ? 'Tenancy of ' . e($tenancy['unit_label']) : 'Tenancy of the whole property' ?></p>
            <div class="record-head">
                <p class="record-ref" id="tn-tenancy-ref"><?= e($tenancy['reference']) ?></p>
                <?= status_badge('tenancy', $status, null, 'badge-lg') ?>
                <?php if ($startsLater): ?><span class="badge badge-info badge-lg">Starts <?= e(format_date($tenancy['start_date'])) ?></span><?php endif; ?>
            </div>
            <dl class="record-facts">
                <div>
                    <dt>Address</dt>
                    <dd><?= e(LandlordPropertyName::display($tenancy['stand_number'])) ?><span class="ws-tn-sub"><?= e($tenancy['address']) ?>, <?= e($tenancy['city']) ?></span></dd>
                </div>
                <div><dt>Unit</dt><dd><?= $tenancy['unit_label'] !== null ? e($tenancy['unit_label']) : 'Whole property' ?></dd></div>
                <div><dt>Landlord</dt><dd><?= e($tenancy['landlord_institution_name']) ?></dd></div>
                <div><dt>Start date</dt><dd><?= e(format_date($tenancy['start_date'])) ?></dd></div>
                <div><dt>End date</dt><dd><?= $tenancy['end_date'] !== null ? e(format_date($tenancy['end_date'])) : 'Open-ended' ?></dd></div>
                <?php if ($tenancy['confirmed_at'] !== null): ?>
                    <div><dt>You confirmed</dt><dd><?= e(format_date($tenancy['confirmed_at'], true)) ?></dd></div>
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
                <?php if ($tenancy['rejected_at'] !== null && $tenancy['rejection_reason'] !== null): ?>
                    <div class="record-fact-prose"><dt>Why it was declined</dt><dd><?= e($tenancy['rejection_reason']) ?></dd></div>
                <?php endif; ?>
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
    $panel = $household;
    $panelId = 'tn-tenancy-household';
    $panelClass = 'span-12';
    $panelEmbedded = false;
    $panelAction = null;
    require __DIR__ . '/../../partials/household-panel.php';
    ?>

<?php if ($chainMode): ?>
    <?php require __DIR__ . '/_chain.php'; ?>
<?php endif; ?>

<?php if ($hasActions): ?>
    <section class="card span-7" aria-labelledby="tn-tenancy-actions">
        <h2 id="tn-tenancy-actions"><?= $status === 'active' ? 'Moving out' : ($chainMode ? 'Not your home?' : 'Is this your home?') ?></h2>
        <?php if (!$chainMode): ?>
            <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <?php endif; ?>

        <?php if ($status === 'awaiting_tenant_confirmation' && $chainMode): ?>
            <form method="post" action="<?= e(url($base . '/reject')) ?>" data-confirm="Decline this tenancy? This cannot be undone.">
                <?= csrf_field() ?>
                <p class="muted">Nothing is on chain for this invitation yet, so you can decline it here.</p>
                <div class="<?= e($fieldClass('rejection_reason')) ?>">
                    <label for="rejection_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="rejection_reason" name="rejection_reason" required minlength="5" maxlength="200"><?= e(old('rejection_reason')) ?></textarea>
                    <?php if (error('rejection_reason') !== null): ?><span class="error-text"><?= e(error('rejection_reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Decline tenancy</button>
            </form>
        <?php elseif ($status === 'awaiting_tenant_confirmation'): ?>
            <div class="grid grid-2">
                <?php if ($identityPending): ?>
                    <div>
                        <h3>Confirm</h3>
                        <div class="alert alert-warning" role="status">
                            Your identity must be checked by an administrator before you can confirm this tenancy.
                            <a href="<?= e(url('/tenant/profile')) ?>">Upload your ID document</a> for review, then come back to confirm.
                            If this is not your tenancy, you can decline it now.
                        </div>
                    </div>
                <?php else: ?>
                    <form method="post" action="<?= e(url($base . '/confirm')) ?>" data-confirm="Confirm that you live (or will live) at this property?">
                        <?= csrf_field() ?>
                        <h3>Confirm</h3>
                        <p>I confirm that I am the tenant of this property for the dates shown.</p>
                        <button type="submit" class="btn btn-primary">Confirm tenancy</button>
                    </form>
                <?php endif; ?>
                <form method="post" action="<?= e(url($base . '/reject')) ?>" data-confirm="Decline this tenancy? This cannot be undone.">
                    <?= csrf_field() ?>
                    <h3>Decline</h3>
                    <div class="<?= e($fieldClass('rejection_reason')) ?>">
                        <label for="rejection_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="rejection_reason" name="rejection_reason" required minlength="5" maxlength="200"><?= e(old('rejection_reason')) ?></textarea>
                        <?php if (error('rejection_reason') !== null): ?><span class="error-text"><?= e(error('rejection_reason')) ?></span><?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-danger">Decline tenancy</button>
                </form>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url($base . '/move-out')) ?>" data-confirm="Record your move-out? The tenancy ends and certificates based on it are revoked.">
                <?= csrf_field() ?>
                <h3>I have moved out</h3>
                <p class="muted">Recording your move-out ends this tenancy. Any proof of residence certificate based on it is revoked immediately.</p>
                <div class="form-row">
                    <div class="<?= e($fieldClass('moved_out_on')) ?>">
                        <label for="moved_out_on">Move-out date <span class="req" aria-hidden="true">*</span></label>
                        <input id="moved_out_on" name="moved_out_on" type="date" required max="<?= e($today) ?>" value="<?= e(old('moved_out_on', $today)) ?>">
                        <?php if (error('moved_out_on') !== null): ?><span class="error-text"><?= e(error('moved_out_on')) ?></span><?php endif; ?>
                    </div>
                    <div class="<?= e($fieldClass('move_out_note')) ?>">
                        <label for="move_out_note">Note</label>
                        <input id="move_out_note" name="move_out_note" type="text" maxlength="200" value="<?= e(old('move_out_note')) ?>">
                    </div>
                </div>
                <button type="submit" class="btn btn-danger">Record move-out</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

    <section class="card <?= $hasActions ? 'span-5' : 'span-12' ?>" aria-labelledby="tn-tenancy-history">
        <div class="section-head">
            <div>
                <h2 id="tn-tenancy-history">Status history</h2>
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
</div>

<p class="muted small">Record <span class="ref"><?= e($tenancy['reference']) ?></span> · last changed <?= e(format_date($tenancy['updated_at'], true)) ?> · retrieved <?= e(format_date($retrievedAt, true)) ?></p>
