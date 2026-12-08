<?php
/**
 * One household for the administrator (plan §1 A6, §4): the record, verification, the members
 * (identity numbers masked) with a mandated delisting per member, former members with who
 * delisted them and why, the proofs of residence, and refused duplicate registrations.
 *
 * @var array<string, mixed> $household
 * @var bool $tenancy_current
 * @var list<array<string, mixed>> $members
 * @var list<array<string, mixed>> $former
 * @var list<array<string, mixed>> $proofs
 * @var list<array<string, mixed>> $attempts
 * @var list<array<string, mixed>> $member_proofs  individual proofs of residence (HouseholdMemberPorService), newest first
 * @var array<string, mixed> $panel  the household panel (HouseholdPanelService::forAdminHousehold)
 */
$status = (string) $household['status'];
$heroState = ['active' => ' is-valid', 'suspended' => ' is-revoked', 'pending_verification' => ' is-expired'][$status] ?? '';
$canVerify = $status === 'pending_verification' && $tenancy_current && $household['head_trust_tier'] !== 'pending';
?>
<div class="page-header">
    <div>
        <h1>Household <?= e($household['reference']) ?></h1>
        <p class="muted mb-0">Registered <?= e(format_date($household['created_at'], true)) ?> by its head of household.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/households')) ?>">Back to households</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="dash">
    <section class="record-hero<?= e($heroState) ?> span-12" aria-labelledby="hh-admin-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain">Household</p>
            <div class="record-head">
                <p class="record-ref" id="hh-admin-ref"><?= e($household['reference']) ?></p>
                <?= status_badge('household', $status, null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Head of household</dt><dd><?= e($household['head_name']) ?></dd></div>
                <div><dt>TVMS reference</dt><dd class="ref"><?= e($household['head_tvms_reference']) ?></dd></div>
                <div><dt>Trust tier</dt><dd><?= status_badge('trust', $household['head_trust_tier']) ?></dd></div>
                <div class="record-fact-wide"><dt>Home</dt><dd><?= e($household['address']) ?>, <?= e($household['city']) ?></dd></div>
                <div><dt>Tenancy</dt><dd><span class="ref"><?= e($household['tenancy_reference']) ?></span> <?= status_badge('tenancy', $household['tenancy_status']) ?></dd></div>
                <div><dt>Tenancy period</dt><dd><?= e(format_date($household['tenancy_start_date'])) ?> – <?= $household['tenancy_end_date'] !== null ? e(format_date((string) $household['tenancy_end_date'])) : 'open-ended' ?></dd></div>
                <div><dt>Verified</dt><dd><?= $household['verified_at'] !== null ? e(format_date((string) $household['verified_at'])) . ($household['verified_by_name'] !== null ? ' by ' . e($household['verified_by_name']) : '') : '<span class="muted">Not yet</span>' ?></dd></div>
            </dl>
            <?php if ($status === 'pending_verification'): ?>
                <ul class="ws-hh-checklist">
                    <li class="<?= $household['head_trust_tier'] !== 'pending' ? 'is-ok' : 'is-bad' ?>"><?= icon($household['head_trust_tier'] !== 'pending' ? 'check-circle' : 'x-circle') ?>Head's identity checked</li>
                    <li class="<?= $tenancy_current ? 'is-ok' : 'is-bad' ?>"><?= icon($tenancy_current ? 'check-circle' : 'x-circle') ?>Tenancy is the head's current tenancy</li>
                    <li class="is-info"><?= icon('users') ?><?= e(count($members)) ?> active member<?= count($members) === 1 ? '' : 's' ?> to review below</li>
                </ul>
                <form method="post" action="<?= e(url('/admin/households/' . $household['id'] . '/verify')) ?>" class="actions" data-confirm="Verify household <?= e($household['reference']) ?>?">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary"<?= $canVerify ? '' : ' disabled' ?>><?= icon('shield-check') ?>Verify household</button>
                </form>
            <?php elseif ($status === 'suspended'): ?>
                <p class="ws-tn-profile-note">Suspended <?= e(format_date((string) $household['suspended_at'])) ?> (<?= e(label((string) $household['suspension_reason'])) ?>). Its proofs read as expired.</p>
            <?php endif; ?>
        </div>
        <div class="record-media"><?= illustration('household') ?></div>
    </section>

    <?php
    // Members and former members through the shared household panel (ages, masked numbers, delisting reasons), with
    // the mandated delisting as each current member's control.
    $panelId = 'hh-admin-members';
    $panelClass = 'span-12';
    $panelEmbedded = false;
    $panelAction = static function (array $member) use ($household, $status): string {
        if ($member['is_head']) {
            return '<span class="badge badge-ink">Head</span>';
        }
        if ($status === 'dissolved' || $member['member_id'] === null) {
            return '';
        }
        $id = (string) $member['member_id'];
        ob_start();
        ?>
        <details class="details-flush ws-hh-delist">
            <summary>Mandate delisting</summary>
            <form method="post" action="<?= e(url('/admin/households/' . $household['id'] . '/members/' . $id . '/delist')) ?>" data-confirm="Delist this member by administrator mandate?" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="mreason-<?= e($id) ?>">Reason <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="mreason-<?= e($id) ?>" name="reason" required minlength="10" maxlength="255" rows="2"></textarea>
                </div>
                <div class="actions"><button type="submit" class="btn btn-small btn-danger">Delist member</button></div>
            </form>
        </details>
        <?php
        return (string) ob_get_clean();
    };
    require __DIR__ . '/../../partials/household-panel.php';
    $panelAction = null;
    ?>

    <section class="card span-8" aria-labelledby="hh-admin-proofs">
        <div class="section-head"><div><h2 id="hh-admin-proofs">Household proofs of residence</h2><p class="muted">Every download is counted and recorded in the audit log.</p></div></div>
        <?php if ($proofs === []): ?>
            <p class="muted mb-0">No proof has been generated for this household.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Reference</th><th scope="col">Status</th><th scope="col">Members</th><th scope="col">Downloads</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($proofs as $proof): ?>
                        <tr>
                            <td><span class="ref"><?= e($proof['reference']) ?></span><span class="ws-admin-cell-sub"><?= e(format_date($proof['issued_at'])) ?> – <?= e(format_date($proof['ends_on'])) ?></span></td>
                            <td><?= status_badge('household_por', $proof['live_status']) ?></td>
                            <td><?= e($proof['member_count']) ?></td>
                            <td><?= e($proof['download_count']) ?></td>
                            <td class="text-right"><?php if ($proof['live_status'] === 'valid'): ?><a class="btn btn-small" href="<?= e(url('/admin/households/proofs/' . $proof['id'] . '/download')) ?>"><?= icon('download') ?>PDF</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card span-4" aria-labelledby="hh-admin-attempts">
        <div class="section-head"><div><h2 id="hh-admin-attempts">Refused registrations</h2></div></div>
        <?php if ($attempts === []): ?>
            <p class="muted mb-0">The head has not tried to register anyone who was active in another household.</p>
        <?php else: ?>
            <p class="muted"><?= e(count($attempts)) ?> attempt<?= count($attempts) === 1 ? '' : 's' ?> to register a person active in another household. Search the person's identity number to see where.</p>
            <ol class="activity-feed">
                <?php foreach ($attempts as $attempt): ?>
                    <li><span class="feed-icon is-warning"><?= icon('alert-triangle') ?></span><p class="feed-text"><strong>Duplicate refused</strong></p><time class="feed-time"><?= e(format_date((string) $attempt['created_at'], true)) ?></time></li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

    <?php $memberProofs = $member_proofs ?? []; ?>
    <section class="card span-12" id="hh-admin-member-proofs" aria-labelledby="hh-admin-member-proofs-title">
        <div class="section-head">
            <div>
                <h2 id="hh-admin-member-proofs-title">Individual proofs of residence</h2>
                <p class="muted">One member's own proof, stating their relationship to the head of household. Revoked when the member is delisted; expired when the household is suspended.</p>
            </div>
            <?php if ($status === 'active' && $members !== []): ?>
                <form method="post" action="<?= e(url('/admin/households/' . $household['id'] . '/member-proofs')) ?>" class="ws-hh-por-generate" novalidate>
                    <?= csrf_field() ?>
                    <label class="sr-only" for="member-proof-member">Member</label>
                    <select id="member-proof-member" name="member" required>
                        <?php foreach ($members as $member): ?>
                            <option value="<?= e($member['id']) ?>"><?= e($member['name']) ?> · <?= e($member['relationship_label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-small btn-primary"><?= icon('certificate') ?>Generate individual proof</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($memberProofs === []): ?>
            <p class="muted mb-0">No individual proof has been generated for this household.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Member</th><th scope="col">Reference</th><th scope="col">Status</th><th scope="col">Issued by</th><th scope="col">Downloads</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($memberProofs as $proof): ?>
                        <tr>
                            <td><?= e($proof['member_name']) ?><span class="ws-admin-cell-sub"><?= e($proof['relationship_label']) ?></span></td>
                            <td><span class="ref"><?= e($proof['reference']) ?></span><span class="ws-admin-cell-sub"><?= e(format_date($proof['issued_at'])) ?> – <?= e(format_date($proof['ends_on'])) ?></span></td>
                            <td><?= status_badge('member_por', $proof['live_status']) ?><?php if ($proof['revocation_reason'] !== null): ?><span class="ws-admin-cell-sub"><?= e(label((string) $proof['revocation_reason'])) ?></span><?php endif; ?></td>
                            <td><?= e(['head' => 'Head of household', 'member' => 'The member', 'admin' => 'Administrator'][$proof['issued_by_role']] ?? '—') ?></td>
                            <td><?= e($proof['download_count']) ?></td>
                            <td class="text-right nowrap"><?php if ($proof['live_status'] === 'valid'): ?>
                                <a class="btn btn-small" href="<?= e(url('/admin/households/member-proofs/' . $proof['id'] . '/download')) ?>"><?= icon('download') ?>PDF</a>
                                <a class="btn btn-small btn-ghost" href="<?= e(url('/admin/households/member-proofs/' . $proof['id'] . '/download?print=1')) ?>" target="_blank" rel="noopener"><?= icon('printer') ?>Print</a>
                            <?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

</div>
