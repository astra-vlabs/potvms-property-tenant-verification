<?php
/**
 * The head of one investigative access request (officer's own request, or a supervisor of the
 * same institution): reference, status, the key facts and the lifecycle so far. The detailed
 * record (purpose, basis, decision note, revocation reason) follows in request_summary.php.
 *
 * @var array<string, mixed> $request presented request (InvestigativeAccessService::presentRequest)
 * @var list<array<string, mixed>> $subjects
 * @var array<string, bool> $can
 * @var string $heroContext request|review — which page shows the head (the review page has its own forms;
 *     on the request page a supervisor's revocation sits here, folded)
 */
$status = (string) $request['status'];
$heroContext ??= 'request';
$scope = $request['approved_scope'] !== [] ? $request['approved_scope'] : $request['requested_scope'];
$approvedSubjects = count(array_filter($subjects, static fn (array $s): bool => $s['status'] === 'approved'));
$edge = match ($status) {
    'approved' => 'is-valid',
    'pending', 'expired' => 'is-expired',
    'denied', 'revoked' => 'is-revoked',
    default => '',
};
$art = match ($status) {
    'pending' => 'feature-audit',
    'approved' => 'role-police',
    'denied' => 'feature-privacy',
    'revoked' => 'feature-encryption',
    default => 'feature-notice',
};
// The access window in the words the detail uses: only a live grant "ends".
[$windowLabel, $windowValue] = match ($status) {
    'approved' => ['Access ends', $request['expires_at']],
    'expired' => ['Access ended', $request['expires_at']],
    'pending', 'denied' => ['Requested expiry', $request['requested_expires_at']],
    default => ['Scheduled expiry', $request['expires_at'] ?? $request['requested_expires_at']],
};

// The lifecycle so far: submitted, the decision, then the grant's end (or where it stands now).
$rail = [['label' => 'Submitted', 'date' => format_date($request['created_at'], true), 'state' => 'is-done']];
if ($status === 'pending') {
    $rail[] = ['label' => 'Supervisor decision', 'date' => 'Waiting', 'state' => 'is-current'];
    $rail[] = ['label' => 'Access window', 'date' => 'Up to ' . format_date($request['requested_expires_at'], true), 'state' => ''];
} elseif ($status === 'denied') {
    $rail[] = ['label' => 'Denied', 'date' => format_date($request['decided_at'], true), 'state' => 'is-done'];
} else {
    $rail[] = ['label' => 'Approved', 'date' => format_date($request['decided_at'], true), 'state' => 'is-done'];
    $rail[] = match ($status) {
        'approved' => ['label' => 'Active now', 'date' => 'Until ' . format_date($request['expires_at'], true), 'state' => 'is-current'],
        'revoked' => ['label' => 'Revoked', 'date' => format_date($request['revoked_at'], true), 'state' => 'is-done'],
        'closed' => ['label' => 'Case closed', 'date' => format_date($request['closed_at'], true), 'state' => 'is-done'],
        default => ['label' => 'Expired', 'date' => format_date($request['expires_at'], true), 'state' => 'is-done'],
    };
}
$showActions = $can['access'] || ($heroContext === 'request' && $can['decide']);
?>
<section class="record-hero ws-zrp-hero<?= $edge !== '' ? ' ' . e($edge) : '' ?>" aria-labelledby="request-ref">
    <div class="record-main">
        <p class="eyebrow eyebrow-plain">Investigative access request</p>
        <div class="record-head">
            <p class="record-ref" id="request-ref"><?= e($request['reference']) ?></p>
            <?php $badgeStatus = $status; require __DIR__ . '/status_badge.php'; ?>
            <?php if ($request['expiring_soon']): ?><span class="badge badge-warning">Ends within 72 hours</span><?php endif; ?>
        </div>
        <dl class="record-facts">
            <div><dt>Requesting officer</dt><dd><?= e($request['officer_name']) ?></dd></div>
            <div><dt>Docket</dt><dd class="mono"><?= e($request['docket']) ?></dd></div>
            <div><dt><?= e($windowLabel) ?></dt><dd><?= e(format_date($windowValue, true)) ?></dd></div>
            <div><dt><?= $request['approved_scope'] !== [] ? 'Approved scope' : 'Requested scope' ?></dt><dd><?= e(implode(', ', array_map('label', $scope))) ?></dd></div>
            <div><dt>Subjects</dt><dd><?= $status !== 'pending' && $status !== 'denied'
                ? e($approvedSubjects) . ' of ' . e(count($subjects)) . ' approved'
                : e(count($subjects)) ?></dd></div>
            <div><dt>Submitted</dt><dd><?= e(format_date($request['created_at'], true)) ?></dd></div>
        </dl>
        <ol class="timeline-rail ws-zrp-rail" aria-label="Request lifecycle">
            <?php foreach ($rail as $step): ?>
                <li<?= $step['state'] !== '' ? ' class="' . e($step['state']) . '"' : '' ?><?= $step['state'] === 'is-current' ? ' aria-current="step"' : '' ?>>
                    <span class="rail-label"><?= e($step['label']) ?></span>
                    <span class="rail-date"><?= e($step['date']) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php if ($showActions): ?>
            <div class="actions">
                <?php if ($can['access']): ?>
                    <a class="btn btn-primary" href="<?= e(url('/zrp/cases/' . $request['id'])) ?>">Open case <?= icon('arrow-right') ?></a>
                <?php endif; ?>
                <?php if ($heroContext === 'request' && $can['decide']): ?>
                    <a class="btn btn-primary" href="<?= e(url('/zrp/review/' . $request['id'])) ?>">Review and decide <?= icon('arrow-right') ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($heroContext === 'request' && $can['revoke']): ?>
            <div class="ws-zrp-hero-revoke">
            <details class="details-flush"<?= error('reason') !== null ? ' open' : '' ?>>
                <summary>Revoke access…</summary>
                <form method="post" action="<?= e(url('/zrp/grants/' . $request['id'] . '/revoke')) ?>" data-confirm="Revoke this access now? The officer loses access immediately." novalidate>
                    <?= csrf_field() ?>
                    <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                        <label for="revoke_reason">Reason for revocation <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="revoke_reason" name="reason" required maxlength="1000"><?= e(old('reason')) ?></textarea>
                        <span class="hint">At least 10 characters. Access ends immediately and the officer sees this reason.</span>
                        <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-danger">Revoke access</button>
                </form>
            </details>
            </div>
        <?php endif; ?>
    </div>
    <div class="record-media"><?= illustration($art) ?></div>
</section>
