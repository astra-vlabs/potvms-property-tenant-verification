<?php
/**
 * The tenant's own identity profile (FR5, §5.4).
 *
 * @var array<string, mixed> $profile  decrypted name, masked identity numbers, trust tier
 * @var list<array<string, mixed>> $requests  identity change requests, newest first
 * @var array<string, array{0: string, 1: string}> $tiers
 * @var array<string, string> $fields
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$tier = (string) $profile['trust_tier'];
$tierKeys = array_keys($tiers);
$level = (int) array_search($tier, $tierKeys, true);
$checked = $profile['identity_checked_at'] !== null;
?>
<div class="page-header">
    <div>
        <h1>My profile</h1>
        <p class="muted mb-0">Your identity on POTVMS, and how far it has been checked.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/documents')) ?>"><?= icon('upload') ?>Identity documents</a>
    </div>
</div>

<?php if ($tier === 'pending' && $profile['identity_review_note'] !== null): ?>
    <div class="alert alert-warning" role="status">
        <p><strong>Your identity check needs attention</strong> (reviewed <?= e(format_date((string) $profile['identity_reviewed_at'], true)) ?>):</p>
        <p><?= e($profile['identity_review_note']) ?></p>
    </div>
<?php endif; ?>

<div class="dash">
    <section class="record-hero<?= $checked ? ' is-valid' : '' ?> span-12" aria-labelledby="tn-profile-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain">Your POTVMS reference: give it to your landlord so they can invite you</p>
            <div class="record-head">
                <p class="record-ref" id="tn-profile-ref"><?= e($profile['tvms_reference']) ?></p>
                <?= status_badge('trust', $tier, null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Full name</dt><dd><?= e($profile['full_name']) ?></dd></div>
                <div><dt>National ID</dt><dd class="mono"><?= e($profile['national_id_masked'] ?? '—') ?></dd></div>
                <div><dt>Passport</dt><dd class="mono"><?= e($profile['passport_masked'] ?? '—') ?></dd></div>
                <div><dt>Registered</dt><dd><?= e(format_date((string) $profile['created_at'], true)) ?></dd></div>
                <div><dt>Identity checked</dt><dd><?= e(format_date($checked ? (string) $profile['identity_checked_at'] : null, true)) ?></dd></div>
            </dl>
            <p class="ws-tn-profile-note">Identity numbers are masked on screen and stored encrypted. You cannot edit them directly: ask for a change below and an administrator will review it.</p>
        </div>
        <?php // Unchecked: the pending drawing (the identity-check art ends in a green check, which reads "done"). ?>
        <div class="record-media"><?= illustration($checked ? 'role-tenant' : 'id-upload') ?></div>
    </section>

    <section class="card span-12" aria-labelledby="tn-tiers">
        <div class="section-head">
            <div>
                <h2 id="tn-tiers">Trust tier</h2>
                <p class="muted">Each tier builds on the one before. Institutions see only what your tier and your certificate allow.</p>
            </div>
        </div>
        <ol class="ws-tn-tier-list">
            <?php foreach ($tiers as $key => [$meaning, $how]): ?>
                <?php
                $index = (int) array_search($key, $tierKeys, true);
                $state = $key === $tier ? 'is-current' : ($index < $level ? 'is-done' : '');
                ?>
                <li class="<?= e($state) ?>"<?= $key === $tier ? ' aria-current="step"' : '' ?>>
                    <span class="ws-tn-tier-mark" aria-hidden="true"><?= $index < $level ? icon('check') : e((string) ($index + 1)) ?></span>
                    <div>
                        <p class="ws-tn-tier-name"><?= e(label($key)) ?><?= $key === $tier ? ' <span class="badge badge-ink">You are here</span>' : '' ?></p>
                        <p class="ws-tn-tier-meaning"><?= e($meaning) ?></p>
                        <p class="ws-tn-tier-how"><?= icon('arrow-right', 'icon-sm') ?><?= e($how) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php if ($tier === 'pending'): ?>
            <p class="muted small mt-1 mb-0">Next step: upload a copy of your national ID or passport under <a href="<?= e(url('/tenant/documents')) ?>">Documents</a> so an administrator can check it.</p>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2>Ask for an identity change</h2>
    <p class="muted">For example after a name change or a new ID card. Upload supporting evidence under Documents.</p>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
    <form method="post" action="<?= e(url('/tenant/profile/change-requests')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="form-row">
            <div class="<?= e($fieldClass('field')) ?>">
                <label for="field">Detail to change <span class="req" aria-hidden="true">*</span></label>
                <select id="field" name="field" required>
                    <?php foreach ($fields as $value => $text): ?>
                        <option value="<?= e($value) ?>"<?= old('field') === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (error('field') !== null): ?><span class="error-text"><?= e(error('field')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('new_value')) ?>">
                <label for="new_value">New value <span class="req" aria-hidden="true">*</span></label>
                <input id="new_value" name="new_value" type="text" required maxlength="150" autocomplete="off">
                <?php if (error('new_value') !== null): ?><span class="error-text"><?= e(error('new_value')) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="<?= e($fieldClass('reason')) ?>">
            <label for="reason">Reason <span class="req" aria-hidden="true">*</span></label>
            <textarea id="reason" name="reason" required maxlength="255" data-min-length="10" data-counter="reason_counter"><?= e(old('reason')) ?></textarea>
            <span class="counter" id="reason_counter" aria-live="polite"></span>
            <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
        </div>
        <p class="muted small">Fields marked <span class="req">*</span> are required.</p>
        <div class="actions">
            <button type="submit" class="btn btn-primary">Submit change request</button>
        </div>
    </form>
</section>

<section class="card">
    <h2>My change requests</h2>
    <?php if ($requests === []): ?>
        <p class="ws-tn-quiet">You have not asked for any identity changes.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">Detail</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Decided</th><th scope="col"></th></tr>
                </thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?= e($fields[$request['field']] ?? label((string) $request['field'])) ?></td>
                        <td class="nowrap"><?= e(format_date((string) $request['created_at'], true)) ?></td>
                        <td><?= status_badge('review', (string) $request['status']) ?></td>
                        <td class="nowrap"><?= e(format_date($request['reviewed_at'] !== null ? (string) $request['reviewed_at'] : null, true)) ?></td>
                        <td><a href="<?= e(url('/tenant/profile/change-requests/' . $request['id'])) ?>">Details</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
