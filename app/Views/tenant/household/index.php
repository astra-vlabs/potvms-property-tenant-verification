<?php
/**
 * Tenant: my household (new-upgrade/IMPLEMENTATION-PLAN.md §4). Three views of one page:
 *   head    the household as a record, its members (masked identity numbers), adding and delisting
 *           members, household proofs of residence, former members, and dissolving;
 *   member  the limited view: the household reference, the head's name and one's own membership;
 *   none    how to register a household in a tenancy lived in now (or why not yet).
 *
 * @var string $mode  head | member | none | no_profile
 * @var array<string, mixed> $household   (head) HouseholdPresenter::household()
 * @var list<array<string, mixed>> $members   (head) active members, the head first
 * @var list<array<string, mixed>> $former    (head) delisted or transferred members
 * @var list<array<string, mixed>> $proofs    (head) proofs with live_status, newest first
 * @var list<array<string, mixed>> $member_proofs  (head) individual proofs of residence (HouseholdMemberPorService), newest first
 * @var list<array<string, mixed>> $own_proofs     (member) the member's own individual proofs, newest first
 * @var bool $spouse_taken
 * @var list<array<string, mixed>> $relink_options  (head, suspended) current tenancies to move to
 * @var array<string, mixed> $membership  (member)
 * @var bool $identity_pending            (none)
 * @var list<array<string, mixed>> $tenancies  (none) current tenancies
 * @var array<string, string> $relationships
 * @var array<string, string> $idTypes
 */

use App\Core\Chart;

$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$fieldError = static fn (string $field): string => error($field) !== null ? '<span class="error-text">' . e(error($field)) . '</span>' : '';
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

    return mb_strtoupper($first . $last);
};
?>
<?php if ($mode === 'head'): ?>
    <?php
    $status = (string) $household['status'];
    $valid = array_values(array_filter($proofs, static fn (array $p): bool => $p['live_status'] === 'valid'));
    $latest = $valid[0] ?? null;
    $canGenerate = $status === 'active' && count($members) >= 2;
    $canAdd = in_array($status, ['pending_verification', 'active'], true);
    $others = count($members) - 1;
    $heroState = ['active' => ' is-valid', 'suspended' => ' is-revoked', 'pending_verification' => ' is-expired'][$status] ?? '';
    // Individual proofs of residence: the newest valid one per member (the list is newest first).
    $memberProofs = $member_proofs ?? [];
    $latestByMember = [];
    foreach ($memberProofs as $memberProof) {
        if ($memberProof['live_status'] === 'valid' && !isset($latestByMember[$memberProof['member_id']])) {
            $latestByMember[$memberProof['member_id']] = $memberProof;
        }
    }
    ?>
    <div class="page-header">
        <div>
            <h1>Household</h1>
            <p class="muted mb-0">The people who live with you, registered under your tenancy. One household proof of residence covers all of them.</p>
        </div>
        <?php if ($latest !== null): ?>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e(url('/tenant/household/proofs/' . $latest['id'] . '/download')) ?>"><?= icon('download') ?>Download household proof</a>
            </div>
        <?php endif; ?>
    </div>

    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>

    <?php if ($status === 'pending_verification'): ?>
        <div class="alert alert-info" role="status">
            <strong>Waiting for verification.</strong> An administrator checks your identity, your tenancy and the people you list. You can add members now; a household proof of residence can be generated once the household is verified.
        </div>
    <?php elseif ($status === 'suspended'): ?>
        <div class="alert alert-warning" role="status">
            <strong>This household is suspended</strong> because tenancy <span class="ref"><?= e($household['tenancy_reference']) ?></span> is no longer your current tenancy (since <?= e(format_date((string) $household['suspended_at'])) ?>). Its proofs of residence read as expired. Move it to the home you live in now, or delist its members and dissolve it.
        </div>
    <?php endif; ?>

    <div class="dash">
        <section class="record-hero<?= e($heroState) ?> span-12" aria-labelledby="hh-ref">
            <div class="record-main">
                <p class="eyebrow eyebrow-plain">Household reference</p>
                <div class="record-head">
                    <p class="record-ref" id="hh-ref"><?= e($household['reference']) ?></p>
                    <?= status_badge('household', $status, null, 'badge-lg') ?>
                </div>
                <dl class="record-facts">
                    <div><dt>Head of household</dt><dd><?= e($household['head_name']) ?></dd></div>
                    <div><dt>Members</dt><dd><?= e(count($members)) ?> active<?= $former !== [] ? ' · ' . e(count($former)) . ' former' : '' ?></dd></div>
                    <div><dt>Tenancy</dt><dd class="ref"><?= e($household['tenancy_reference']) ?></dd></div>
                    <div class="record-fact-wide"><dt>Home</dt><dd><?= e($household['address']) ?>, <?= e($household['city']) ?></dd></div>
                    <div><dt>Registered</dt><dd><?= e(format_date($household['created_at'])) ?></dd></div>
                    <div><dt>Verified</dt><dd><?= $household['verified_at'] !== null ? e(format_date((string) $household['verified_at'])) : '<span class="muted">Not yet</span>' ?></dd></div>
                </dl>
            </div>
            <div class="record-media"><?= illustration('household') ?></div>
        </section>

        <div class="kpi-row span-12">
            <?= Chart::statTile('Active members', count($members), ['hint' => 'you and ' . $others . ' other' . ($others === 1 ? '' : 's'), 'zero' => false]) ?>
            <?= Chart::statTile('Valid proofs', count($valid), ['hint' => $latest !== null ? 'until ' . format_date($latest['valid_to']) : ($status === 'active' ? 'generate one below' : 'after verification')]) ?>
            <?= Chart::statTile('Downloads', array_sum(array_column($proofs, 'download_count')), ['hint' => 'every download is recorded']) ?>
        </div>

        <?php if ($relink_options !== []): ?>
            <section class="card span-12" aria-labelledby="hh-relink">
                <div class="section-head"><div><h2 id="hh-relink">Move the household to your current home</h2><p class="muted">The household keeps its members and history, and is verified again at the new address.</p></div></div>
                <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/relink')) ?>" class="ws-hh-tenancy-form" novalidate>
                    <?= csrf_field() ?>
                    <fieldset class="ws-hh-tenancies">
                        <legend class="sr-only">Tenancy</legend>
                        <?php foreach ($relink_options as $i => $option): ?>
                            <label class="ws-hh-tenancy">
                                <input type="radio" name="tenancy_id" value="<?= e($option['id']) ?>"<?= $i === 0 ? ' checked' : '' ?>>
                                <span><strong><?= e($option['address']) ?>, <?= e($option['city']) ?></strong><span class="muted small">Tenancy <span class="ref"><?= e($option['reference']) ?></span> · since <?= e(format_date($option['start_date'])) ?></span></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <div class="actions"><button type="submit" class="btn btn-primary"><?= icon('home') ?>Move household</button></div>
                </form>
            </section>
        <?php endif; ?>

        <section class="span-8" aria-labelledby="hh-members">
            <div class="section-head">
                <div><h2 id="hh-members">Members</h2><p class="muted">Identity numbers are masked on screen and stored encrypted.</p></div>
            </div>
            <ul class="ws-hh-members">
                <?php foreach ($members as $member): ?>
                    <li class="ws-hh-member<?= $member['is_head'] ? ' is-head' : '' ?>">
                        <span class="ws-hh-avatar" aria-hidden="true"><?= e($initials((string) $member['name'])) ?></span>
                        <div class="ws-hh-member-main">
                            <p class="ws-hh-member-name"><?= e($member['name']) ?> <span class="badge <?= $member['is_head'] ? 'badge-ink' : 'badge-plain' ?>"><?= e($member['relationship_label']) ?></span></p>
                            <p class="ws-hh-member-meta">
                                <span><?= e($member['id_type_label']) ?> <span class="mono"><?= e($member['id_masked']) ?></span></span>
                                <?php if ($member['date_of_birth'] !== null): ?><span>Born <?= e(format_date((string) $member['date_of_birth'])) ?></span><?php endif; ?>
                                <span>Since <?= e(format_date((string) $member['registered_at'])) ?></span>
                            </p>
                            <?php $own = $latestByMember[$member['id']] ?? null; ?>
                            <?php if ($status === 'active' || $own !== null): ?>
                                <div class="ws-hh-por">
                                    <p class="ws-hh-por-label"><?= icon('certificate', 'icon-sm') ?><?php if ($own !== null): ?><span>Individual proof</span><span class="ref"><?= e($own['reference']) ?></span><span class="ws-hh-por-until">valid until <?= e(format_date($own['valid_to'])) ?></span><?php else: ?><span>No individual proof of residence yet</span><?php endif; ?></p>
                                    <div class="ws-hh-por-actions">
                                        <?php if ($own !== null): ?>
                                            <a class="btn btn-small" href="<?= e(url('/tenant/household/member-proofs/' . $own['id'] . '/download')) ?>"><?= icon('download') ?>Download</a>
                                            <a class="btn btn-small btn-ghost" href="<?= e(url('/tenant/household/member-proofs/' . $own['id'] . '/download?print=1')) ?>" target="_blank" rel="noopener" aria-label="Print individual proof <?= e($own['reference']) ?> (opens the PDF)"><?= icon('printer') ?>Print</a>
                                        <?php endif; ?>
                                        <?php if ($status === 'active'): ?>
                                            <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/members/' . $member['id'] . '/proofs')) ?>">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-small<?= $own === null ? '' : ' btn-ghost' ?>" aria-label="Generate an individual proof of residence for <?= e($member['name']) ?>"><?= icon($own === null ? 'plus' : 'certificate') ?><?= $own === null ? 'Generate proof of residence' : 'New proof' ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (!$member['is_head']): ?>
                            <details class="details-flush ws-hh-delist">
                                <summary>Delist</summary>
                                <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/members/' . $member['id'] . '/delist')) ?>" data-confirm="Delist <?= e($member['name']) ?>? They leave the household; the record is kept." novalidate>
                                    <?= csrf_field() ?>
                                    <fieldset class="ws-hh-outcome">
                                        <legend>Why are they leaving?</legend>
                                        <label><input type="radio" name="outcome" value="delisted" checked> Moved out</label>
                                        <label><input type="radio" name="outcome" value="transferred"> Joining another household</label>
                                    </fieldset>
                                    <div class="field">
                                        <label for="reason-<?= e($member['id']) ?>">Reason <span class="req" aria-hidden="true">*</span></label>
                                        <input id="reason-<?= e($member['id']) ?>" name="reason" type="text" required minlength="3" maxlength="255" autocomplete="off" placeholder="For example: moved to study in Bulawayo">
                                    </div>
                                    <div class="actions"><button type="submit" class="btn btn-small btn-danger">Delist member</button></div>
                                </form>
                            </details>
                        <?php else: ?>
                            <span class="ws-hh-you">You</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <aside class="card span-4 ws-hh-rules" aria-labelledby="hh-rules">
            <h2 id="hh-rules">How a household works</h2>
            <ol class="ws-hh-rule-list">
                <li><span class="ws-hh-rule-mark"><?= icon('users', 'icon-sm') ?></span><span><strong>One household per person.</strong> Someone active in another household must be delisted there first.</span></li>
                <li><span class="ws-hh-rule-mark"><?= icon('user-check', 'icon-sm') ?></span><span><strong>One spouse.</strong> Children, relatives and dependants such as a maid have no limit.</span></li>
                <li><span class="ws-hh-rule-mark"><?= icon('clock', 'icon-sm') ?></span><span><strong>History is kept.</strong> Delisting ends a membership; it is never erased.</span></li>
                <li><span class="ws-hh-rule-mark"><?= icon('home', 'icon-sm') ?></span><span><strong>Tied to your tenancy.</strong> When it ends, the household is suspended and its proofs expire.</span></li>
            </ol>
        </aside>

        <?php if ($canAdd): ?>
            <section class="card span-12" aria-labelledby="hh-add">
                <div class="section-head">
                    <div><h2 id="hh-add">Add a member</h2><p class="muted">Children without a national ID can be registered with their birth certificate number.</p></div>
                </div>
                <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/members')) ?>" class="form-wide ws-hh-add" novalidate>
                    <?= csrf_field() ?>
                    <div class="form-row">
                        <div class="<?= e($fieldClass('full_name')) ?>">
                            <label for="full_name">Full name <span class="req" aria-hidden="true">*</span></label>
                            <input id="full_name" name="full_name" type="text" required maxlength="150" autocomplete="off">
                            <?= $fieldError('full_name') ?>
                        </div>
                        <div class="<?= e($fieldClass('relationship')) ?>">
                            <label for="relationship">Relationship to you <span class="req" aria-hidden="true">*</span></label>
                            <select id="relationship" name="relationship" required>
                                <?php foreach ($relationships as $value => $text): ?>
                                    <?php $spouseOff = $value === 'spouse' && $spouse_taken; ?>
                                    <option value="<?= e($value) ?>"<?= old('relationship') === $value ? ' selected' : '' ?><?= $spouseOff ? ' disabled' : '' ?>><?= e($text) ?><?= $spouseOff ? ' (already registered)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $fieldError('relationship') ?>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="<?= e($fieldClass('id_type')) ?>">
                            <label for="id_type">Identity document <span class="req" aria-hidden="true">*</span></label>
                            <select id="id_type" name="id_type" required>
                                <?php foreach ($idTypes as $value => $text): ?>
                                    <option value="<?= e($value) ?>"<?= old('id_type') === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $fieldError('id_type') ?>
                        </div>
                        <div class="<?= e($fieldClass('identity_number')) ?>">
                            <label for="identity_number">Identity number <span class="req" aria-hidden="true">*</span></label>
                            <input id="identity_number" name="identity_number" type="text" required maxlength="40" autocomplete="off" spellcheck="false" placeholder="63-123456 A 42">
                            <?= $fieldError('identity_number') ?>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="<?= e($fieldClass('date_of_birth')) ?>">
                            <label for="date_of_birth">Date of birth <span class="muted small">(optional)</span></label>
                            <input id="date_of_birth" name="date_of_birth" type="date" max="<?= e(date('Y-m-d')) ?>">
                            <?= $fieldError('date_of_birth') ?>
                        </div>
                        <div class="<?= e($fieldClass('dependent_role')) ?>">
                            <label for="dependent_role">Role in the household <span class="muted small">(dependants only)</span></label>
                            <input id="dependent_role" name="dependent_role" type="text" maxlength="60" value="<?= e(old('dependent_role')) ?>" placeholder="For example: maid, caregiver">
                            <?= $fieldError('dependent_role') ?>
                        </div>
                    </div>
                    <div class="actions">
                        <button type="submit" class="btn btn-primary"><?= icon('plus') ?>Add member</button>
                        <p class="muted small mb-0">Every attempt is recorded. You are never told which household someone already belongs to.</p>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <section class="span-12" id="hh-proofs" aria-labelledby="hh-proofs-title">
            <div class="section-head">
                <div>
                    <h2 id="hh-proofs-title">Household proof of residence</h2>
                    <p class="muted">One document listing every member: a snapshot of the day it is generated. Later changes never alter an earlier proof.</p>
                </div>
                <?php if ($canGenerate): ?>
                    <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/proofs')) ?>" class="actions">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary"><?= icon('certificate') ?>Generate household proof</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if ($proofs === []): ?>
                <div class="card">
                    <div class="empty-state empty-state-compact">
                        <div class="empty-art"><?= illustration('empty-documents') ?></div>
                        <p><?= e(match (true) {
                            $status !== 'active' => 'A proof can be generated once an administrator has verified your household.',
                            count($members) < 2 => 'Add at least one member first. For yourself alone, request a certificate.',
                            default => 'No proof generated yet. Generate one to present to a bank, a school or an authority.',
                        }) ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="ws-hh-proofs">
                    <?php foreach ($proofs as $proof): ?>
                        <?php $isValid = $proof['live_status'] === 'valid'; ?>
                        <article class="record-hero record-hero-compact <?= $isValid ? 'is-valid' : 'is-expired' ?>">
                            <div class="record-main">
                                <div class="record-head"><p class="record-ref"><?= e($proof['reference']) ?></p><?= status_badge('household_por', $proof['live_status']) ?></div>
                                <dl class="record-facts">
                                    <div><dt>Generated</dt><dd><?= e(format_date($proof['issued_at'])) ?></dd></div>
                                    <div><dt><?= $isValid ? 'Valid until' : 'Expired on' ?></dt><dd><?= e(format_date($proof['ends_on'])) ?></dd></div>
                                    <div><dt>Members listed</dt><dd><?= e($proof['member_count']) ?></dd></div>
                                    <div><dt>Downloads</dt><dd><?= e($proof['download_count']) ?><?= $proof['last_downloaded_at'] !== null ? ' · last ' . e(format_date((string) $proof['last_downloaded_at'])) : '' ?></dd></div>
                                </dl>
                                <?php if ($isValid): ?>
                                    <div class="actions"><a class="btn btn-small" href="<?= e(url('/tenant/household/proofs/' . $proof['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a></div>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="span-12" id="member-proofs" aria-labelledby="hh-member-proofs-title">
            <div class="section-head">
                <div>
                    <h2 id="hh-member-proofs-title">Individual proofs of residence</h2>
                    <p class="muted">One person's own proof that they live here, stating how they relate to you as head of household. Generate one from a member above; it is revoked if the person is delisted.</p>
                </div>
            </div>
            <?php if ($memberProofs === []): ?>
                <div class="card">
                    <div class="empty-state empty-state-compact">
                        <div class="empty-art"><?= illustration('empty-documents') ?></div>
                        <p><?= e($status === 'active'
                            ? 'No individual proof yet. Use "Generate proof of residence" on a member, for example for a school or a bank account in their own name.'
                            : 'Individual proofs can be generated once an administrator has verified your household.') ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th scope="col">Member</th><th scope="col">Proof</th><th scope="col">Status</th><th scope="col">Downloads</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                            <tbody>
                            <?php foreach ($memberProofs as $memberProof): ?>
                                <tr>
                                    <td><?= e($memberProof['member_name']) ?><span class="ws-admin-cell-sub"><?= e($memberProof['relationship_label']) ?></span></td>
                                    <td><span class="ref"><?= e($memberProof['reference']) ?></span><span class="ws-admin-cell-sub"><?= e(format_date($memberProof['issued_at'])) ?> – <?= e(format_date($memberProof['ends_on'])) ?></span></td>
                                    <td><?= status_badge('member_por', $memberProof['live_status']) ?></td>
                                    <td><?= e($memberProof['download_count']) ?></td>
                                    <td class="text-right nowrap"><?php if ($memberProof['live_status'] === 'valid'): ?>
                                        <a class="btn btn-small" href="<?= e(url('/tenant/household/member-proofs/' . $memberProof['id'] . '/download')) ?>"><?= icon('download') ?>PDF</a>
                                        <a class="btn btn-small btn-ghost" href="<?= e(url('/tenant/household/member-proofs/' . $memberProof['id'] . '/download?print=1')) ?>" target="_blank" rel="noopener"><?= icon('printer') ?>Print</a>
                                    <?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($former !== []): ?>
            <section class="card span-12" aria-labelledby="hh-former">
                <div class="section-head"><div><h2 id="hh-former">Former members</h2><p class="muted">Kept as the household's history.</p></div></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Name</th><th scope="col">Relationship</th><th scope="col">Member</th><th scope="col">Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($former as $member): ?>
                            <tr>
                                <td><?= e($member['name']) ?></td>
                                <td><?= e($member['relationship_label']) ?></td>
                                <td class="nowrap"><?= e(format_date((string) $member['registered_at'])) ?> – <?= e(format_date((string) $member['delisted_at'])) ?></td>
                                <td><?= status_badge('member', (string) $member['status']) ?><?= $member['delisted_by_role'] === 'admin' ? ' <span class="muted small">by an administrator</span>' : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <section class="card span-12 ws-hh-danger" aria-labelledby="hh-dissolve">
            <div>
                <h2 id="hh-dissolve">Dissolve the household</h2>
                <p class="muted mb-0"><?= $others > 0
                    ? 'Delist the other ' . e($others) . ' member' . ($others === 1 ? '' : 's') . ' first. The head of household leaves last, when the household is dissolved.'
                    : 'Ends the household and your membership. Its history and proofs are kept.' ?></p>
            </div>
            <form method="post" action="<?= e(url('/tenant/household/' . $household['id'] . '/dissolve')) ?>" data-confirm="Dissolve household <?= e($household['reference']) ?>? This cannot be undone.">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-danger"<?= $others > 0 ? ' disabled' : '' ?>>Dissolve household</button>
            </form>
        </section>
    </div>

<?php elseif ($mode === 'member'): ?>
    <div class="page-header">
        <div>
            <h1>Household</h1>
            <p class="muted mb-0">You are registered as a member of a household. Only its head of household can change the membership.</p>
        </div>
    </div>
    <div class="dash">
        <section class="record-hero<?= $membership['household_status'] === 'active' ? ' is-valid' : '' ?> span-12" aria-labelledby="hh-member-ref">
            <div class="record-main">
                <p class="eyebrow eyebrow-plain">Your household</p>
                <div class="record-head">
                    <p class="record-ref" id="hh-member-ref"><?= e($membership['household_reference']) ?></p>
                    <?= status_badge('household', (string) $membership['household_status'], null, 'badge-lg') ?>
                </div>
                <dl class="record-facts">
                    <div><dt>Head of household</dt><dd><?= e($membership['head_name']) ?></dd></div>
                    <div><dt>You are registered as</dt><dd><?= e($membership['relationship_label']) ?></dd></div>
                    <div><dt>Member since</dt><dd><?= e(format_date($membership['registered_at'])) ?></dd></div>
                    <div><dt>City</dt><dd><?= e($membership['city']) ?></dd></div>
                </dl>
                <p class="ws-tn-profile-note">If you have moved out, ask the head of household to delist you. You can then join another household or register your own.</p>
            </div>
            <div class="record-media"><?= illustration('household') ?></div>
        </section>

        <?php $ownProofs = $own_proofs ?? []; ?>
        <section class="span-12" id="member-proofs" aria-labelledby="hh-own-proofs-title">
            <div class="section-head">
                <div>
                    <h2 id="hh-own-proofs-title">Your individual proof of residence</h2>
                    <p class="muted">Your own proof that you live at the household's address as <?= e(mb_strtolower((string) $membership['relationship_label'])) ?> of <?= e($membership['head_name']) ?>. The household proof that lists everyone stays with the head of household.</p>
                </div>
                <?php if ($membership['household_status'] === 'active'): ?>
                    <form method="post" action="<?= e(url('/tenant/household/' . $membership['household_id'] . '/members/' . $membership['id'] . '/proofs')) ?>" class="actions">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary"><?= icon('certificate') ?>Generate my proof</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if ($ownProofs === []): ?>
                <div class="card">
                    <div class="empty-state empty-state-compact">
                        <div class="empty-art"><?= illustration('empty-documents') ?></div>
                        <p><?= e($membership['household_status'] === 'active'
                            ? 'No proof generated yet. Generate one to present to a school, a bank or an authority.'
                            : 'A proof can be generated once the household is verified and its tenancy is current.') ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="ws-hh-proofs">
                    <?php foreach ($ownProofs as $proof): ?>
                        <?php $isValid = $proof['live_status'] === 'valid'; ?>
                        <article class="record-hero record-hero-compact <?= $isValid ? 'is-valid' : ($proof['live_status'] === 'revoked' ? 'is-revoked' : 'is-expired') ?>">
                            <div class="record-main">
                                <div class="record-head"><p class="record-ref"><?= e($proof['reference']) ?></p><?= status_badge('member_por', $proof['live_status']) ?></div>
                                <dl class="record-facts">
                                    <div><dt>Generated</dt><dd><?= e(format_date($proof['issued_at'])) ?></dd></div>
                                    <div><dt><?= $isValid ? 'Valid until' : ($proof['live_status'] === 'revoked' ? 'Revoked on' : 'Expired on') ?></dt><dd><?= e(format_date($proof['ends_on'])) ?></dd></div>
                                    <div><dt>Downloads</dt><dd><?= e($proof['download_count']) ?></dd></div>
                                </dl>
                                <?php if ($isValid): ?>
                                    <div class="actions">
                                        <a class="btn btn-small" href="<?= e(url('/tenant/household/member-proofs/' . $proof['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a>
                                        <a class="btn btn-small btn-ghost" href="<?= e(url('/tenant/household/member-proofs/' . $proof['id'] . '/download?print=1')) ?>" target="_blank" rel="noopener"><?= icon('printer') ?>Print</a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

<?php else: ?>
    <?php
    $noProfile = $mode === 'no_profile';
    $pending = !$noProfile && $identity_pending;
    $tenancies = $noProfile ? [] : $tenancies;
    [$title, $lead] = match (true) {
        $noProfile => ['Your identity profile is not set up yet.', 'A household is registered by a tenant with a checked identity.'],
        $pending => ['Your identity must be checked first.', 'An administrator checks the identity document you upload. Then you can register the people who live with you.'],
        $tenancies === [] => ['A household lives in a home you rent now.', 'Register a household once a tenancy your landlord recorded is confirmed by you and has started.'],
        default => ['Register your household.', 'List the people who live with you, your spouse, children, relatives and dependants, under your tenancy. One household proof of residence then covers all of them.'],
    };
    ?>
    <div class="page-header">
        <div>
            <h1>Household</h1>
            <p class="muted mb-0">A household groups the people who live with you under your tenancy.</p>
        </div>
    </div>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
    <div class="dash">
        <section class="focus-panel span-12" aria-labelledby="hh-start">
            <div class="focus-copy">
                <p class="eyebrow">Households</p>
                <h2 class="focus-title" id="hh-start"><?= e($title) ?></h2>
                <p class="focus-lead"><?= e($lead) ?></p>
                <?php if ($tenancies !== [] && !$pending): ?>
                    <form method="post" action="<?= e(url('/tenant/household')) ?>" class="ws-hh-tenancy-form" novalidate>
                        <?= csrf_field() ?>
                        <fieldset class="ws-hh-tenancies">
                            <legend class="sr-only">The home your household lives in</legend>
                            <?php foreach ($tenancies as $i => $option): ?>
                                <label class="ws-hh-tenancy">
                                    <input type="radio" name="tenancy_id" value="<?= e($option['id']) ?>"<?= $i === 0 ? ' checked' : '' ?>>
                                    <span><strong><?= e($option['address']) ?>, <?= e($option['city']) ?></strong><span class="muted small">Tenancy <span class="ref"><?= e($option['reference']) ?></span> · since <?= e(format_date($option['start_date'])) ?></span></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <div class="actions"><button type="submit" class="btn btn-primary"><?= icon('plus') ?>Register household</button></div>
                    </form>
                <?php else: ?>
                    <div class="actions">
                        <a class="btn btn-primary" href="<?= e(url($pending || $noProfile ? '/tenant/profile' : '/tenant/tenancies')) ?>"><?= $pending || $noProfile ? 'Your profile and trust tier' : 'My tenancies' ?> <?= icon('arrow-right') ?></a>
                    </div>
                <?php endif; ?>
            </div>
            <div class="focus-media"><?= illustration('household') ?></div>
        </section>

        <section class="span-12" aria-labelledby="hh-steps">
            <div class="section-head"><div><h2 id="hh-steps">How it works</h2></div></div>
            <ol class="ws-hh-steps">
                <li><span class="ws-hh-step-no">1</span><div><strong>Register</strong><p>You become the head of household, tied to the tenancy you live in now.</p></div></li>
                <li><span class="ws-hh-step-no">2</span><div><strong>Add members</strong><p>Spouse, children (a birth certificate is enough), relatives and dependants.</p></div></li>
                <li><span class="ws-hh-step-no">3</span><div><strong>Verification</strong><p>An administrator checks the household before any proof is issued.</p></div></li>
                <li><span class="ws-hh-step-no">4</span><div><strong>Proof of residence</strong><p>One PDF lists everyone, with a QR code anyone can check.</p></div></li>
            </ol>
        </section>
    </div>
<?php endif; ?>
