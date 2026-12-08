<?php
/**
 * Platform administrator: decide one certificate request.
 *
 * @var array<string, mixed> $request
 * @var list<array{label: string, ok: bool}> $eligibility
 * @var list<array<string, mixed>> $documents
 * @var array<string, mixed>|null $certificate
 * @var list<string> $actions
 * @var array<string, mixed>|null $integrityPanel with the chain layer on and the certificate anchored, its tamper-detection
 *      panel (IntegrityPanelService::embed)
 */
$status = (string) $request['status'];
$ownerLabel = ['verification_request' => 'This request', 'tenant_profile' => 'Tenant identity', 'tenancy' => 'Tenancy'];
$allEligible = array_filter($eligibility, static fn (array $check): bool => !$check['ok']) === [];
?>
<div class="page-header">
    <div>
        <h1>Certificate request <span class="ref"><?= e($request['reference']) ?></span></h1>
        <p class="muted">
            Submitted <?= e(format_date($request['created_at'], true)) ?> ·
            <?= status_badge('request', $status) ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/verification-requests')) ?>">Back to queue</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php
// The request's path so far: done steps are ink, the step it is at now is current, later ones hollow.
$decided = $request['decided_at'] !== null ? format_date($request['decided_at']) : '';
$steps = [['Submitted', format_date($request['created_at']), 'is-done']];
$steps[] = match ($status) {
    'requested' => ['Review', 'Not started', 'is-current'],
    'under_review' => ['Under review', 'In progress', 'is-current'],
    default => ['Reviewed', '', 'is-done'],
};
$steps[] = match ($status) {
    'more_info_requested' => ['More information requested', $decided !== '' ? $decided . ' · waiting for the tenant' : 'Waiting for the tenant', 'is-current'],
    'approved' => ['Approved', $decided, 'is-done'],
    'rejected' => ['Rejected', $decided, 'is-current'],
    default => ['Decision', '', ''],
};
if ($status !== 'rejected') {
    $steps[] = $certificate !== null
        ? match ((string) $certificate['live_status']) {
            'revoked' => ['Certificate revoked', format_date($certificate['revoked_at'] ?? $certificate['updated_at'] ?? null), 'is-current'],
            'expired' => ['Certificate expired', format_date($certificate['expires_at']), 'is-current'],
            default => ['Certificate valid', 'Until ' . format_date($certificate['expires_at']), 'is-current'],
        }
        : ['Certificate issued', '', ''];
}
?>
<section class="card ws-admin-rail-card" aria-label="Request progress">
    <ol class="timeline-rail">
        <?php foreach ($steps as [$stepLabel, $stepDate, $stepClass]): ?>
            <li<?= $stepClass !== '' ? ' class="' . e($stepClass) . '"' : '' ?><?= $stepClass === 'is-current' ? ' aria-current="step"' : '' ?>>
                <span class="rail-label"><?= e($stepLabel) ?></span>
                <span class="rail-date"><?= $stepDate !== '' ? e($stepDate) : '&nbsp;' ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
</section>

<div class="grid grid-2">
    <section class="card">
        <h2>Tenant</h2>
        <dl class="dl">
            <dt>POTVMS reference</dt>
            <dd class="ref"><?= e($request['tvms_reference']) ?></dd>
            <dt>Full name</dt>
            <dd><?= e($request['tenant_name']) ?></dd>
            <dt>Identity</dt>
            <dd><?= status_badge('trust', (string) $request['trust_tier']) ?></dd>
        </dl>
    </section>

    <section class="card">
        <h2>Tenancy and property</h2>
        <dl class="dl">
            <dt>Tenancy</dt>
            <dd><span class="ref"><?= e($request['tenancy_reference']) ?></span> <?= status_badge('tenancy', (string) $request['tenancy_status']) ?></dd>
            <dt>Period</dt>
            <dd><?= e(format_date($request['tenancy_start_date'])) ?> – <?= $request['tenancy_end_date'] !== null ? e(format_date($request['tenancy_end_date'])) : 'open-ended' ?></dd>
            <dt>Stand number</dt>
            <dd><?= e($request['stand_number']) ?><?= $request['unit_label'] !== null ? ' · ' . e($request['unit_label']) : '' ?></dd>
            <dt>Address</dt>
            <dd><?= e($request['address']) ?>, <?= e($request['city']) ?></dd>
            <dt>Council endorsement</dt>
            <dd><?= status_badge('endorsement', (string) $request['endorsement_status']) ?></dd>
        </dl>
    </section>
</div>

<section class="card">
    <h2>Request</h2>
    <dl class="dl">
        <dt>Address on the certificate</dt>
        <dd><?= (int) $request['disclose_address'] === 1 ? 'Printed' : "Withheld at the holder's request (city only)" ?></dd>
        <dt>Tenant's note</dt>
        <dd><?= $request['tenant_note'] !== null ? nl2br(e($request['tenant_note'])) : '<span class="muted">—</span>' ?></dd>
        <?php if ($request['decision_reason'] !== null): ?>
            <dt><?= $status === 'rejected' ? 'Rejection reason' : 'Last note to the tenant' ?></dt>
            <dd><?= nl2br(e($request['decision_reason'])) ?></dd>
        <?php endif; ?>
        <?php if ($request['decided_at'] !== null): ?>
            <dt>Last decision</dt>
            <dd><?= e(format_date($request['decided_at'], true)) ?><?= $request['decided_by_name'] !== null ? ' by ' . e($request['decided_by_name']) : '' ?></dd>
        <?php endif; ?>
        <dt>Last updated</dt>
        <dd><?= e(format_date($request['updated_at'], true)) ?></dd>
    </dl>
</section>

<div class="grid grid-2">
    <section class="card">
        <h2>Eligibility</h2>
        <ul class="stack">
            <?php foreach ($eligibility as $check): ?>
                <li>
                    <span class="badge <?= $check['ok'] ? 'badge-success' : 'badge-danger' ?>"><?= $check['ok'] ? 'Yes' : 'No' ?></span>
                    <?= e($check['label']) ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (!$allEligible && in_array('approve', $actions, true)): ?>
            <p class="small muted">Approval will be refused until every check passes.</p>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Supporting documents</h2>
        <?php if ($documents === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>No documents have been uploaded for this tenant, tenancy or request.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Document</th>
                        <th scope="col">Linked to</th>
                        <th scope="col">Uploaded</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($documents as $document): ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('/admin/documents/' . $document['id'])) ?>"><?= e(label($document['document_type'])) ?></a>
                                <span class="small muted"><?= e($document['original_name']) ?></span>
                            </td>
                            <td><?= e($ownerLabel[$document['owner_type']] ?? label($document['owner_type'])) ?></td>
                            <td class="nowrap"><?= e(format_date($document['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2>Decision</h2>
    <?php if ($actions === []): ?>
        <p class="muted mb-0">
            <?php if ($status === 'more_info_requested'): ?>
                Waiting for the tenant to answer your request for more information.
            <?php else: ?>
                This request is <?= e(strtolower(label($status))) ?>; no further decision is possible.
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <?php if (in_array('review', $actions, true)): ?>
        <form method="post" action="<?= e(url('/admin/verification-requests/' . $request['id'] . '/review')) ?>">
            <?= csrf_field() ?>
            <p>Open the review to approve, reject or ask the tenant for more information.</p>
            <button type="submit" class="btn btn-primary">Start review</button>
        </form>
    <?php endif; ?>

    <?php if (in_array('approve', $actions, true)): ?>
        <form method="post" action="<?= e(url('/admin/verification-requests/' . $request['id'] . '/approve')) ?>"
              data-confirm="Approve this request and issue the certificate now?">
            <?= csrf_field() ?>
            <p>Approving issues the certificate immediately. Its validity is capped by the platform setting and never goes beyond the tenancy end date.</p>
            <button type="submit" class="btn btn-primary">Approve and issue certificate</button>
        </form>
    <?php endif; ?>

    <?php if (in_array('more_info', $actions, true)): ?>
        <form method="post" action="<?= e(url('/admin/verification-requests/' . $request['id'] . '/more-info')) ?>" class="mt-1" novalidate>
            <?= csrf_field() ?>
            <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
                <label for="note">Ask the tenant for more information <span class="req" aria-hidden="true">*</span></label>
                <textarea id="note" name="note" maxlength="500" required><?= e(old('note')) ?></textarea>
                <span class="hint">The tenant sees this note and can answer it.</span>
                <?php if (error('note') !== null): ?>
                    <span class="error-text"><?= e(error('note')) ?></span>
                <?php endif; ?>
            </div>
            <button type="submit" class="btn">Request more information</button>
        </form>
    <?php endif; ?>

    <?php if (in_array('reject', $actions, true)): ?>
        <form method="post" action="<?= e(url('/admin/verification-requests/' . $request['id'] . '/reject')) ?>" class="mt-1" novalidate
              data-confirm="Reject this request?">
            <?= csrf_field() ?>
            <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                <label for="reason">Reason for rejection <span class="req" aria-hidden="true">*</span></label>
                <textarea id="reason" name="reason" maxlength="500" required><?= e(old('reason')) ?></textarea>
                <span class="hint">Shown to the tenant.</span>
                <?php if (error('reason') !== null): ?>
                    <span class="error-text"><?= e(error('reason')) ?></span>
                <?php endif; ?>
            </div>
            <button type="submit" class="btn btn-danger">Reject request</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($certificate !== null): ?>
    <?php $certificateStatus = (string) $certificate['live_status']; ?>
    <section class="card">
        <h2>Issued certificate</h2>
        <p class="small muted">As certified at issue. Later changes to the property or the tenant's profile do not alter an issued certificate.</p>
        <dl class="dl">
            <dt>Certificate reference</dt>
            <dd class="ref"><?= e($certificate['reference']) ?></dd>
            <dt>Status</dt>
            <dd><?= status_badge('certificate', (string) $certificateStatus) ?></dd>
            <dt>Certified holder</dt>
            <dd><?= e($certificate['holder_name']) ?></dd>
            <dt>Certified address</dt>
            <dd>
                <?= e($certificate['certified_address']) ?>, <?= e($certificate['certified_city']) ?>
                <?php if ((int) $certificate['disclose_address'] !== 1): ?>
                    <span class="small muted">(not printed: withheld at the holder's request)</span>
                <?php endif; ?>
            </dd>
            <dt>Issued</dt>
            <dd><?= e(format_date($certificate['issued_at'], true)) ?></dd>
            <dt>Valid until</dt>
            <dd><?= e(format_date($certificate['expires_at'], true)) ?></dd>
            <?php if ($certificate['revoked_at'] !== null): ?>
                <dt>Revoked</dt>
                <dd><?= e(format_date($certificate['revoked_at'], true)) ?><?= $certificate['revoked_reason'] !== null ? ' — ' . e($certificate['revoked_reason']) : '' ?></dd>
            <?php endif; ?>
            <?php if (($certificate['chain'] ?? null) !== null): ?>
                <?php
                $onChain = $certificate['chain'];
                $what = $onChain['action'] === 'revoke_certificate' ? 'Revocation' : 'Issue';
                [$chainText, $chainTone] = match ($onChain['stage']) {
                    'queued' => [$what . ' queued for the chain' . ($onChain['error'] !== null ? ': the chain is not answering, it is retried automatically' : ''), 'warning'],
                    'pending' => [$what . ' sent, waiting for a block', 'warning'],
                    'confirmed', 'applied' => [$what . ' anchored in block ' . number_format((int) $onChain['block_number']), 'success'],
                    default => [$what . ' not anchored' . ($onChain['error_text'] !== null ? ': ' . $onChain['error_text'] : ''), 'muted'],
                };
                ?>
                <dt>On chain</dt>
                <dd>
                    <span class="badge badge-<?= e($chainTone) ?>"><?= e($chainText) ?></span>
                    <?php if (in_array($onChain['stage'], ['confirmed', 'applied'], true)): ?>
                        <a class="small" href="<?= e(url('/admin/chain/integrity/certificate/' . $certificate['id'])) ?>">Compare with the chain</a>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>
        </dl>

        <?php if (($certificate['chain_action'] ?? null) !== null): ?>
            <?php // Path B: POTVMS signs it; the indicator follows the worker's send live (partials/chain-action.php, §20). ?>
            <?php $chainAction = $certificate['chain_action']; require __DIR__ . '/../../partials/chain-action.php'; ?>
        <?php endif; ?>

        <?php if ($certificateStatus === 'valid'): ?>
            <form method="post" action="<?= e(url('/admin/certificates/' . $certificate['id'] . '/revoke')) ?>" class="mt-1" novalidate
                  data-confirm="Revoke this certificate? This cannot be undone: a revoked certificate never becomes valid again.">
                <?= csrf_field() ?>
                <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                    <label for="revoke-reason">Reason for revocation <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="revoke-reason" name="reason" maxlength="255" required>
                    <span class="hint">For example suspected fraud. The public verification page shows "Revoked" from the next scan.</span>
                </div>
                <button type="submit" class="btn btn-danger">Revoke certificate</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php // The issued certificate's chain of custody while the chain layer is on (chain/provenance/_timeline.php). ?>
<?php $provenanceOptions = ['id' => 'provenance']; require __DIR__ . '/../../chain/provenance/_timeline.php'; ?>

<?php if (($integrityPanel ?? null) !== null): ?>
    <?php // integrity-viz: the register against the certificate's anchored commitment (chain/integrity/_panel.php). ?>
    <?php $panel = $integrityPanel; require __DIR__ . '/../../chain/integrity/_panel.php'; ?>
<?php endif; ?>
