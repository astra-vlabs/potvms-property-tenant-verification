<?php
/**
 * The request as submitted and decided (officer's own request, or a supervisor of the same
 * institution): purpose, basis, scope and every decision with its written reason. The key
 * facts and the lifecycle sit above it in request_hero.php.
 *
 * @var array<string, mixed> $request
 */
$scopeText = static fn (array $scope): string => $scope === [] ? '—' : implode(', ', array_map('label', $scope));
?>
<section class="card ws-zrp-detail" aria-labelledby="request-details">
    <div class="section-head">
        <div>
            <h2 id="request-details">Request details</h2>
            <p class="muted">As submitted by <?= e($request['officer_name']) ?>, and every decision since.</p>
        </div>
    </div>
    <dl class="dl">
        <dt>Docket reference</dt>
        <dd class="mono"><?= e($request['docket']) ?></dd>
        <dt>Lawful purpose</dt>
        <dd><?= nl2br(e($request['lawful_purpose'])) ?></dd>
        <dt>Authorisation basis</dt>
        <dd><?= nl2br(e($request['authorisation_basis'])) ?></dd>
        <dt>Requested scope</dt>
        <dd><?= e($scopeText($request['requested_scope'])) ?></dd>
        <dt>Requested expiry</dt>
        <dd><?= e(format_date($request['requested_expires_at'], true)) ?></dd>
        <?php if ($request['decided_at'] !== null): ?>
            <dt>Decision</dt>
            <dd>
                <?= e($request['approved_scope'] !== [] ? 'Approved' : 'Denied') ?>
                by <?= e($request['decided_by_name']) ?> on <?= e(format_date($request['decided_at'], true)) ?>
                <?php if ($request['approved_scope'] !== [] && count($request['approved_scope']) < count($request['requested_scope'])): ?>
                    <span class="badge badge-info">Scope narrowed</span>
                <?php endif; ?>
            </dd>
            <?php if ($request['decision_reason'] !== null): ?>
                <dt>Supervisor's note</dt>
                <dd><?= nl2br(e($request['decision_reason'])) ?></dd>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($request['approved_scope'] !== []): ?>
            <dt>Approved scope</dt>
            <dd><?= e($scopeText($request['approved_scope'])) ?></dd>
            <dt><?= e(match ($request['status']) {
                'approved' => 'Access ends',
                'expired' => 'Access ended',
                default => 'Scheduled expiry',
            }) ?></dt>
            <dd>
                <?= e(format_date($request['expires_at'], true)) ?>
                <?php if ($request['expiring_soon']): ?><span class="badge badge-warning">Ends within 72 hours</span><?php endif; ?>
            </dd>
        <?php endif; ?>
        <?php if ($request['revoked_at'] !== null): ?>
            <dt>Revoked</dt>
            <dd>by <?= e($request['revoked_by_name']) ?> on <?= e(format_date($request['revoked_at'], true)) ?></dd>
            <dt>Revocation reason</dt>
            <dd><?= nl2br(e($request['revoke_reason'])) ?></dd>
        <?php endif; ?>
        <?php if ($request['closed_at'] !== null): ?>
            <dt>Case closed</dt>
            <dd><?= e(format_date($request['closed_at'], true)) ?></dd>
        <?php endif; ?>
    </dl>
</section>
