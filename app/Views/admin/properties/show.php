<?php
/**
 * Administrator's review of one property: endorsement decision and management transfer.
 *
 * @var array<string, mixed> $property
 * @var string $address
 * @var list<array<string, mixed>> $units
 * @var list<array<string, mixed>> $history
 * @var array<string, int> $tenancy_counts
 * @var int $open_tenancies
 * @var list<array<string, mixed>> $transfer_targets
 * @var string $retrieved_at
 * @var array<string, mixed>|null $onChain  with the chain layer on, the property's chain state and the administrator's
 *      own chain steps (PropertyChainService::adminPanel): the council endorses on chain, so there is no endorse
 *      button here; an edited or transferred property is re-committed and moved on chain from _chain.php
 * @var array<string, mixed>|null $integrityPanel with the chain layer on and the property anchored, its tamper-detection
 *      panel (IntegrityPanelService::embed)
 */
$base = '/admin/properties/' . $property['id'];
$onChain ??= null;
$chainStage = $onChain['facts']['stage'] ?? null;
$isMulti = $property['occupancy_type'] === 'multi';
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1><span class="ref"><?= e($property['stand_number']) ?></span></h1>
        <p class="muted mb-0">
            <?= status_badge('endorsement', (string) $property['endorsement_status']) ?>
            Managed by <?= e($property['institution_name']) ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/properties')) ?>">Back to queue</a>
    </div>
</div>

<div class="grid grid-2">
    <section class="card">
        <h2>Property details</h2>
        <dl class="dl">
            <dt>Stand/cadastre number</dt>
            <dd class="ref"><?= e($property['stand_number']) ?></dd>
            <dt>Street address</dt>
            <dd><?= e($address) ?></dd>
            <dt>City/town</dt>
            <dd><?= e($property['city']) ?></dd>
            <dt>Suburb/locality</dt>
            <dd><?= e($property['locality'] ?? '—') ?><?= ($property['ward'] ?? null) !== null ? ' · ' . e($property['ward']) : '' ?></dd>
            <dt>Property type</dt>
            <dd><?= e(label($property['property_type'])) ?></dd>
            <dt>Occupancy</dt>
            <dd><?= e($isMulti ? 'Multi-occupancy (' . count($units) . ' units)' : 'Single occupancy') ?></dd>
            <dt>Managing institution</dt>
            <dd><?= e($property['institution_name']) ?> <span class="muted">(<?= e($property['institution_code']) ?>, <?= e(str_replace('_', ' ', (string) $property['institution_type'])) ?>)</span></dd>
            <dt>Registered</dt>
            <dd><?= e(format_date($property['created_at'], true)) ?></dd>
            <dt>Last change</dt>
            <dd><?= e(format_date($property['updated_at'], true)) ?></dd>
        </dl>
    </section>

    <section class="card">
        <h2>Council endorsement</h2>
        <dl class="dl">
            <dt>Status</dt>
            <dd><?= status_badge('endorsement', (string) $property['endorsement_status']) ?></dd>
            <?php if ($property['endorsed_at'] !== null): ?>
                <dt>Decided</dt>
                <dd><?= e(format_date($property['endorsed_at'], true)) ?><?= $property['endorsed_by_name'] !== null ? ' by ' . e($property['endorsed_by_name']) : '' ?></dd>
            <?php endif; ?>
            <?php if ($property['endorsement_note'] !== null): ?>
                <dt><?= $property['endorsement_status'] === 'pending' ? 'Previous note' : 'Note' ?></dt>
                <dd><?= e($property['endorsement_note']) ?></dd>
            <?php endif; ?>
        </dl>

        <?php if ($onChain !== null): ?>
            <?php
            [$chainText, $chainTone] = match ($chainStage) {
                'none', 'anchoring' => ['Not anchored on chain yet: the landlord anchors it first.', ''],
                'changed' => ['Changed since it was anchored: it is re-committed before the council can endorse (see On chain below).', ''],
                'anchored', 'endorsing' => ['Anchored on chain by its landlord: ready for the council to endorse.', ''],
                'endorsed' => ['Endorsed on chain by the council.', 'is-good'],
                default => ['Changed after the council endorsed it on chain: the chain still holds the endorsed version until you re-commit it (see On chain below).', 'is-bad'],
            };
            ?>
            <?php if ($property['endorsement_status'] === 'pending'): ?>
                <p class="chain-message mt-1"><?= icon('nodes') ?><span><strong>Awaiting council endorsement on chain.</strong> With the blockchain layer on, a council endorser signs the endorsement with the council's own wallet; POTVMS records it when the chain has confirmed it.</span></p>
            <?php endif; ?>
            <p class="chain-message <?= e($chainTone) ?>"><?= icon($chainTone === 'is-good' ? 'check-circle' : 'info') ?><span><?= e($chainText) ?><?php if (($onChain['facts']['commit']['block_number'] ?? null) !== null): ?> <span class="chain-code">block <?= e(number_format((int) $onChain['facts']['commit']['block_number'])) ?></span><?php endif; ?></span></p>
            <?php if ($property['endorsement_status'] === 'pending'): ?>
                <form method="post" action="<?= e(url($base . '/reject')) ?>" class="mt-1" data-confirm="Reject <?= e($property['stand_number']) ?>? The landlord will see your note and can resubmit.">
                    <?= csrf_field() ?>
                    <div class="<?= e($fieldClass('note')) ?>">
                        <label for="reject_note">Rejection note <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="reject_note" name="note" required maxlength="255" aria-describedby="reject_note_hint"><?= e(old('note')) ?></textarea>
                        <span class="hint" id="reject_note_hint">Required. Tell the landlord what to correct. Do not include personal details.</span>
                        <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-danger">Reject</button>
                </form>
            <?php endif; ?>
        <?php elseif ($property['endorsement_status'] === 'pending'): ?>
            <p class="muted small mt-1">Check the stand number and address against the council or deeds record before deciding.</p>
            <form method="post" action="<?= e(url($base . '/endorse')) ?>" data-confirm="Endorse <?= e($property['stand_number']) ?>? Certificates can then be issued for this property.">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="endorse_note">Endorsement note</label>
                    <input id="endorse_note" name="note" type="text" maxlength="255" aria-describedby="endorse_note_hint">
                    <span class="hint" id="endorse_note_hint">Optional, e.g. the council reference checked.</span>
                </div>
                <button type="submit" class="btn btn-primary">Endorse</button>
            </form>
            <form method="post" action="<?= e(url($base . '/reject')) ?>" class="mt-1" data-confirm="Reject <?= e($property['stand_number']) ?>? The landlord will see your note and can resubmit.">
                <?= csrf_field() ?>
                <div class="<?= e($fieldClass('note')) ?>">
                    <label for="reject_note">Rejection note <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="reject_note" name="note" required maxlength="255" aria-describedby="reject_note_hint"><?= e(old('note')) ?></textarea>
                    <span class="hint" id="reject_note_hint">Required. Tell the landlord what to correct. Do not include personal details.</span>
                    <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Reject</button>
            </form>
        <?php else: ?>
            <p class="muted small mt-1">Only pending properties can be decided. A rejected property returns to the queue when its landlord corrects and resubmits it.</p>
        <?php endif; ?>
    </section>
</div>

<?php if ($onChain !== null): ?>
    <?php require __DIR__ . '/_chain.php'; ?>
<?php endif; ?>

<?php if (($integrityPanel ?? null) !== null): ?>
    <?php // integrity-viz: the register against the property's anchored commitment (chain/integrity/_panel.php). ?>
    <?php $panel = $integrityPanel; require __DIR__ . '/../../chain/integrity/_panel.php'; ?>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2>Transfer management</h2>
        <?php if ($open_tenancies > 0): ?>
            <div class="alert alert-warning" role="status">
                This property has <?= e($open_tenancies) ?> open <?= $open_tenancies === 1 ? 'tenancy' : 'tenancies' ?>
                (draft, awaiting confirmation, active or disputed). Tenancies are bound to the institution that created them,
                so management can move only after they end.
            </div>
        <?php elseif ($transfer_targets === []): ?>
            <p class="empty">There is no other active landlord institution to transfer to.</p>
        <?php else: ?>
            <form method="post" action="<?= e(url($base . '/transfer')) ?>" data-confirm="Move management of <?= e($property['stand_number']) ?>? The current institution loses access immediately.">
                <?= csrf_field() ?>
                <div class="<?= e($fieldClass('institution_code')) ?>">
                    <label for="institution_code">New managing institution <span class="req" aria-hidden="true">*</span></label>
                    <select id="institution_code" name="institution_code" required>
                        <option value="">Choose an institution</option>
                        <?php foreach ($transfer_targets as $institution): ?>
                            <option value="<?= e($institution['code']) ?>"<?= old('institution_code') === $institution['code'] ? ' selected' : '' ?>>
                                <?= e($institution['name']) ?> (<?= e($institution['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (error('institution_code') !== null): ?><span class="error-text"><?= e(error('institution_code')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('reason')) ?>">
                    <label for="reason">Reason for the transfer <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="reason" name="reason" required maxlength="255"><?= e(old('reason')) ?></textarea>
                    <span class="hint">At least 10 characters, e.g. "Owner appointed a new managing agent (letter dated ...)". Kept in the management history.</span>
                    <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Transfer management</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Management history</h2>
        <ol class="timeline">
            <?php foreach (array_reverse($history) as $period): ?>
                <li>
                    <strong><?= e($period['institution_name']) ?></strong>
                    <?php if ($period['to_date'] === null): ?><span class="badge badge-info">Current</span><?php endif; ?>
                    <div class="when">
                        <?= e(format_date($period['from_date'])) ?> – <?= $period['to_date'] !== null ? e(format_date($period['to_date'])) : 'present' ?>
                        <?= $period['changed_by_name'] !== null ? '· recorded by ' . e($period['changed_by_name']) : '' ?>
                    </div>
                    <?php if ($period['reason'] !== null): ?>
                        <div class="small muted"><?= e($period['reason']) ?></div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
</div>

<section class="card">
    <h2>Occupancy summary</h2>
    <?php if ($tenancy_counts === []): ?>
        <p class="muted">No tenancies recorded.</p>
    <?php else: ?>
        <dl class="dl">
            <?php foreach ($tenancy_counts as $status => $count): ?>
                <dt><?= e(label($status)) ?></dt>
                <dd><?= e($count) ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <?php if ($isMulti && $units !== []): ?>
        <div class="table-wrap mt-1">
            <table class="table">
                <thead>
                <tr><th scope="col">Unit</th><th scope="col">Occupancy</th><th scope="col">Status</th><th scope="col" class="text-right">Open tenancies</th></tr>
                </thead>
                <tbody>
                <?php foreach ($units as $unit): ?>
                    <tr>
                        <td><?= e($unit['label']) ?></td>
                        <td><?= e(label($unit['occupancy_type'])) ?></td>
                        <td><span class="badge <?= $unit['status'] === 'active' ? 'badge-success' : 'badge-muted' ?>"><?= e(label($unit['status'])) ?></span></td>
                        <td class="text-right"><?= e($unit['open_tenancies']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<p class="muted small">Reference <span class="ref"><?= e($property['stand_number']) ?></span> · retrieved <?= e(format_date($retrieved_at, true)) ?> · this view was logged.</p>
